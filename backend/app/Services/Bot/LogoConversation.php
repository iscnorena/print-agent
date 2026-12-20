<?php

namespace App\Services\Bot;

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Services\Logos\LogoDesk;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Animar mi logo" in the chat: takes the logo, asks which animation and sends a watermarked sample.
 */
class LogoConversation
{
    public const ACTIVITY = 'logo';

    public const CANCEL = 'logo-cancel';

    public const ANOTHER = 'logo-another';

    /** Followed by the render they want: the buttons of every sample stay in the chat. */
    public const ACCEPT_PREFIX = 'logo-accept:';

    public const ANIMATION_PREFIX = 'logo-anim:';

    /** Samples a customer may ask for in 24 hours. */
    private const DAILY_SAMPLES = 3;

    private const AGAIN = 'Si quieres animar un logo, escribe: animar mi logo';

    public function __construct(private WhatsAppClient $whatsApp, private LogoDesk $desk) {}

    /**
     * Whether the customer's next picture or document is their logo.
     */
    public function isWaiting(Customer $customer): bool
    {
        return LogoOrder::draftFor($customer)?->status->takesLogo() ?? false;
    }

    public function start(Business $business, Customer $customer): void
    {
        $draft = LogoOrder::draftFor($customer);
        if ($draft !== null) {
            $this->desk->cancel($draft);
        }
        $this->desk->start($business, $customer);

        $this->whatsApp->sendButtons(
            $business,
            $customer,
            'Mándame tu logo y te lo regreso animado, en video. Te enseño una muestra antes de que decidas.'
                ."\n\nSale mejor si lo mandas como *documento*, en PNG o SVG. Como foto también sirve, pero puede perder calidad."
                ."\n\nAl mandarlo confirmas que el logo es tuyo o que tienes permiso para usarlo.",
            [self::CANCEL => 'Cancelar'],
        );
    }

    /**
     * They moved on to something else before there was a sample.
     */
    public function forget(Customer $customer): void
    {
        $draft = LogoOrder::draftFor($customer);
        if ($draft?->status->takesLogo()) {
            $this->desk->cancel($draft);
        }
    }

    /**
     * @throws MediaRejected when it is no logo (the message is for the customer)
     * @throws RequestException when Meta could not hand over the file
     */
    public function addLogo(Customer $customer, string $mediaId, ?string $filename): void
    {
        $order = LogoOrder::draftFor($customer);
        if ($order === null) {
            return;
        }
        try {
            $info = $this->whatsApp->mediaInfo($mediaId);
            if ($info['size'] > LogoDesk::MAX_LOGO_BYTES) {
                throw MediaRejected::tooLarge(intdiv(LogoDesk::MAX_LOGO_BYTES, 1024));
            }
            $this->desk->keepLogo($order, $this->whatsApp->download($info['url']), $filename);
        } catch (MediaRejected $e) {
            throw new MediaRejected($e->getMessage().' Si lo que quieres es imprimir, escribe: quiero imprimir', previous: $e);
        }
        $this->askAnimation($order, 'Ya tengo tu logo. ¿Cómo quieres que se mueva?');
    }

    /**
     * Handle a text or a button. False when the message is not about a logo.
     *
     * @param  bool  $quoting  the bot is also asking about a print order, which gets the plain answers
     */
    public function handle(Business $business, Customer $customer, string $input, bool $quoting): bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->trim(' .!?')->toString();
        $isButton = $input === self::CANCEL || $input === self::ANOTHER || Str::startsWith($input, [self::ACCEPT_PREFIX, self::ANIMATION_PREFIX]);
        $order = LogoOrder::draftFor($customer);

        if ($order === null) {
            if ($isButton) {
                $this->whatsApp->sendText($business, $customer, $this->closedReply($customer, $input));

                return true;
            }
            if (! self::asksToAnimate($text) || ! $business->animatesLogos($customer)) {
                return false;
            }
            $this->start($business, $customer);

            return true;
        }

        if ($input === self::CANCEL || (! $quoting && preg_match('/^(no|no gracias|ya no|cancelar?|cancela(lo|la)?)$/', $text) === 1)) {
            $this->desk->cancel($order);
            $this->whatsApp->sendText($business, $customer, 'Listo, no animo nada. '.self::AGAIN);

            return true;
        }

        return match ($order->status) {
            LogoOrderStatus::AwaitingLogo => $this->whileAwaitingLogo($order, $text, $isButton),
            LogoOrderStatus::Rendering => $this->whileRendering($order, $text, $isButton),
            default => $this->whileChoosing($order, $input, $text, $quoting),
        };
    }

    /**
     * Tell the customer how their sample went. False when Meta failed, to try again.
     */
    public function tell(LogoRender $render): bool
    {
        $order = $render->order;
        $business = $order->business;
        $customer = $order->customer;
        if ($customer === null || $render->is_final || $render->told_at !== null || in_array($render->status, LogoRenderStatus::pending(), true)) {
            return true;
        }
        // Cancelled meanwhile: nothing to say.
        if ($order->status !== LogoOrderStatus::Rendering || $order->files_deleted_at !== null) {
            $render->update(['told_at' => now()]);

            return true;
        }
        // WhatsApp does not let the bot write: it goes out with the customer's next message.
        if (! $this->whatsApp->withinServiceWindow($business, $customer)) {
            return true;
        }

        $sent = match ($render->status) {
            LogoRenderStatus::Done => $this->sendSample($render),
            LogoRenderStatus::Failed => $this->askAnimation($order, trim('No pude hacer esa muestra. '.$render->message).' Elige otra animación o mándame tu logo en otro archivo.'),
            default => $this->whatsApp->sendText($business, $customer, 'Tu logo necesita que lo vea una persona. Te mando la muestra por aquí en cuanto quede.') !== null,
        };
        if ($sent) {
            $render->update(['told_at' => now()]);
        }

        return $sent;
    }

    /**
     * What was ready while WhatsApp did not let us write: the customer just did.
     */
    public function tellPending(Customer $customer): void
    {
        LogoRender::query()
            ->whereNull('told_at')
            ->whereNotNull('finished_at')
            ->whereHas('order', fn ($query) => $query->where('customer_id', $customer->id))
            ->with(['order.business', 'order.customer'])
            ->orderBy('id')
            ->get()
            ->each(function (LogoRender $render): void {
                $this->tell($render);
            });
    }

    private function whileAwaitingLogo(LogoOrder $order, string $text, bool $isButton): bool
    {
        if (self::asksToAnimate($text)) {
            $this->start($order->business, $order->customer);

            return true;
        }
        if ($isButton || preg_match('/^(ok|okey|va|sale|si|gracias|bueno|perfecto|ahorita|ahi (te )?va|un momento|espera(me)?|dame un momento|ahorita (te )?lo mando)$/', $text) === 1) {
            $this->whatsApp->sendText($order->business, $order->customer, 'Aquí espero tu logo.');

            return true;
        }
        // They moved on to something else: their next files are to print again.
        $this->desk->cancel($order);

        return false;
    }

    private function whileRendering(LogoOrder $order, string $text, bool $isButton): bool
    {
        if (! $isButton && ! self::asksToAnimate($text) && preg_match('/^(como vas?|como va mi logo|ya (esta|quedo)( mi logo)?|y mi logo|mi logo|cuanto falta)$/', $text) !== 1) {
            return false;
        }
        $isMaking = $order->renders()->whereIn('status', LogoRenderStatus::pending())->exists();
        $this->whatsApp->sendText($order->business, $order->customer, $isMaking
            ? 'Sigo animando tu logo. Te mando la muestra por aquí en cuanto quede.'
            : 'Una persona está viendo tu logo. Te mando la muestra por aquí en cuanto quede.');

        return true;
    }

    private function whileChoosing(LogoOrder $order, string $input, string $text, bool $quoting): bool
    {
        if (str_starts_with($input, self::ANIMATION_PREFIX)) {
            $this->animate($order, LogoAnimation::tryFrom(substr($input, strlen(self::ANIMATION_PREFIX))));

            return true;
        }
        $wantsIt = ! $quoting && $order->status === LogoOrderStatus::Sampled
            && preg_match('/^((si,? )?(quiero|me gusta|me quedo con) (este|ese|esta|esa)|me gusta|me encanta|lo quiero)$/', $text) === 1;
        if ($wantsIt || str_starts_with($input, self::ACCEPT_PREFIX)) {
            $samples = $order->renders()->where('status', LogoRenderStatus::Done)->get();
            $sample = $wantsIt ? $samples->last() : $samples->find((int) substr($input, strlen(self::ACCEPT_PREFIX)));
            if ($sample === null) {
                $this->askAnimation($order, 'Esa muestra ya no está activa. ¿Cómo quieres que se mueva?');

                return true;
            }
            $this->desk->choose($order, $sample);
            $this->whatsApp->sendText($order->business, $order->customer, "Va, tu folio es *{$order->folio}*. En un momento te escribimos con el precio y cómo pagarlo. Con tu pago te mando el video sin marca de agua.");

            return true;
        }
        if ($input === self::ANOTHER || self::asksToAnimate($text)) {
            $this->askAnimation($order, '¿Cómo quieres que se mueva?');

            return true;
        }

        return false;
    }

    private function animate(LogoOrder $order, ?LogoAnimation $animation): void
    {
        if ($animation === null || ($animation->needsSvg() && ! $order->isSvg())) {
            $this->askAnimation($order, 'Esa animación no se puede con tu logo. Elige otra:');

            return;
        }
        if ($this->desk->samplesToday($order->customer) >= self::DAILY_SAMPLES) {
            $this->whatsApp->sendText($order->business, $order->customer, 'Ya te hice '.self::DAILY_SAMPLES.' muestras hoy. Si te gustó una, toca *Quiero este* debajo de ella. Mañana puedo hacerte otra.');

            return;
        }
        // Before queueing: the worker may be faster than this message.
        $this->whatsApp->sendText($order->business, $order->customer, 'Estoy animando tu logo. Te mando la muestra en unos minutos. Si tardo, escríbeme: ¿cómo vas?');
        $this->desk->request($order, $animation);
    }

    private function askAnimation(LogoOrder $order, string $text): bool
    {
        if ($order->status === LogoOrderStatus::Rendering) {
            $order->update(['status' => LogoOrderStatus::Choosing]);
        }
        $rows = [];
        foreach (LogoAnimation::cases() as $animation) {
            if (! $animation->needsSvg() || $order->isSvg()) {
                $rows[self::ANIMATION_PREFIX.$animation->value] = $animation->label();
            }
        }

        return $this->whatsApp->sendList($order->business, $order->customer, $text, 'Ver animaciones', $rows) !== null;
    }

    private function sendSample(LogoRender $render): bool
    {
        $order = $render->order;
        try {
            $video = (string) Storage::disk(config('printing.disk'))->get((string) $render->video_path);
            $media = $this->whatsApp->uploadMedia($order->business, $video, 'muestra.mp4', 'video/mp4');
        } catch (RequestException|ConnectionException $e) {
            logger()->error('WhatsApp: could not send a logo sample', ['render_id' => $render->id, 'error' => $e->getMessage()]);

            return false;
        }
        if ($this->whatsApp->sendVideo($order->business, $order->customer, $media, 'Muestra: '.$render->animation->label()) === null) {
            return false;
        }
        $order->update(['status' => LogoOrderStatus::Sampled]);
        $this->whatsApp->sendButtons(
            $order->business,
            $order->customer,
            "¿Te gustó «{$render->animation->label()}»? El video final va sin marca de agua.",
            [self::ACCEPT_PREFIX.$render->id => 'Quiero este', self::ANOTHER => 'Probar otra', self::CANCEL => 'Cancelar'],
        );

        return true;
    }

    /**
     * A button of an order that is over.
     */
    private function closedReply(Customer $customer, string $input): string
    {
        $chosen = LogoOrder::query()->where('customer_id', $customer->id)->where('status', LogoOrderStatus::Chosen)->latest('id')->first();

        return $chosen !== null && $input !== self::CANCEL
            ? "Ya tengo apartado tu logo con el folio *{$chosen->folio}*. Si quieres animar otro, escribe: animar mi logo"
            : 'Ese logo ya no está activo. '.self::AGAIN;
    }

    private static function asksToAnimate(string $text): bool
    {
        return preg_match('/\banim\w*\b.*\blogo(tipo)?s?\b|\blogo(tipo)?s?\b.*\b(anim\w*|(en|con) movimiento|se mueva)\b/', $text) === 1;
    }
}
