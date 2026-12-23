<?php

namespace App\Services\Logos;

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Enums\Sticker;
use App\Exceptions\MediaRejected;
use App\Jobs\TellLogoResult;
use App\Models\Business;
use App\Models\Customer;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Services\Alerts\TelegramClient;
use App\Services\Bot\Stickers;
use App\Services\Orders\OrderQuote;
use App\Services\Payments\OnlinePayments;
use App\Services\Payments\PaymentText;
use App\Services\Payments\TransferReceipts;
use App\Services\WhatsApp\WhatsAppClient;
use finfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The life of an animated logo: the customer's file, the queue of videos to make and their results.
 * The videos are made by a separate worker that asks for them (routes "logos.*"), because opening
 * strangers' files in a browser is kept away from this project.
 */
class LogoDesk
{
    public const MAX_LOGO_BYTES = 10 * 1024 * 1024;

    /** WhatsApp's limit for a video. */
    public const MAX_VIDEO_BYTES = 16 * 1024 * 1024;

    /** Days a chosen logo waits for its payment. */
    public const PAYMENT_DAYS = 7;

    /** A render without news for this long goes back to the queue: the worker stopped or lost the network. */
    private const TAKEN_MINUTES = 10;

    private const MAX_ATTEMPTS = 3;

    private const EXTENSIONS = ['image/svg+xml' => 'svg', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(private TelegramClient $telegram, private OnlinePayments $payments, private WhatsAppClient $whatsApp, private Stickers $stickers) {}

    public function start(Business $business, ?Customer $customer): LogoOrder
    {
        $provider = $business->sender();

        return LogoOrder::create([
            'business_id' => $business->id,
            'provider_id' => $provider->id,
            'customer_id' => $customer?->id,
            'status' => LogoOrderStatus::AwaitingLogo,
            'price' => $customer !== null ? $provider->price_logo ?? 500 : null,
        ]);
    }

    /**
     * Keep the file exactly as it came: turning it into a PDF, as for printing, would lose the
     * transparency. Sending another one replaces it.
     *
     * @throws MediaRejected when it is no logo we can animate (the message is for the customer)
     */
    public function keepLogo(LogoOrder $order, string $contents, ?string $name): void
    {
        if (strlen($contents) > self::MAX_LOGO_BYTES) {
            throw new MediaRejected('Tu logo pesa más de 10 MB. Mándame uno más ligero, en PNG o SVG.');
        }
        $mime = self::mime($contents);
        if ($mime === null) {
            throw new MediaRejected('Ese archivo no me sirve para animarlo. Mándame tu logo en PNG, SVG, JPG o WebP.');
        }

        $disk = Storage::disk(config('printing.disk'));
        $old = $order->logo_path;
        $path = $order->storageDir().'/'.Str::uuid().'.'.self::EXTENSIONS[$mime];
        $disk->put($path, $contents);
        $order->update([
            'status' => LogoOrderStatus::Choosing,
            'logo_name' => mb_substr(trim(basename(str_replace('\\', '/', (string) $name))), -200) ?: 'logo.'.self::EXTENSIONS[$mime],
            'logo_path' => $path,
            'logo_mime' => $mime,
        ]);
        if ($old !== null) {
            $disk->delete($old);
        }
    }

    /**
     * Put a video in the queue: a sample, or the final one once it is paid.
     */
    public function request(LogoOrder $order, LogoAnimation $animation, bool $final = false, ?string $background = null): LogoRender
    {
        if ($animation->needsSvg() && ! $order->isSvg()) {
            throw new InvalidArgumentException('That animation needs an SVG.');
        }
        if ($final && $order->paid_at === null) {
            throw new InvalidArgumentException('The final video is made once the order is paid.');
        }

        if (! $final) {
            $order->update(['status' => LogoOrderStatus::Rendering]);
        }

        return $order->renders()->create([
            'animation' => $animation,
            'is_final' => $final,
            'background' => $background,
            'status' => LogoRenderStatus::Queued,
        ]);
    }

    /**
     * Samples of the last 24 hours; the ones that failed do not count against the customer.
     */
    public function samplesToday(Customer $customer): int
    {
        return LogoRender::query()
            ->whereHas('order', fn ($query) => $query->where('customer_id', $customer->id))
            ->where('is_final', false)
            ->where('status', '!=', LogoRenderStatus::Failed)
            ->where('created_at', '>', now()->subDay())
            ->count();
    }

    /**
     * The customer wants this sample: folio, how to pay it, and a notice for the shop.
     */
    public function choose(LogoOrder $order, LogoRender $sample): void
    {
        $phone = (string) $order->customer?->phone;
        $order->update([
            'status' => LogoOrderStatus::Chosen,
            'folio' => 'L'.$order->id.($phone !== '' ? '-'.substr($phone, -4) : ''),
            'animation' => $sample->animation,
            'accepted_at' => now(),
        ]);
        $this->paymentLink($order);

        $this->tellProvider($order, 'Quieren un logo animado, falta que lo paguen');
        $this->write($order, "Tu folio es *{$order->folio}*.\n\n".self::paymentText($order));
    }

    /**
     * The link to pay online, made again when the one the customer had expired.
     */
    public function paymentLink(LogoOrder $order): ?string
    {
        TransferReceipts::customerPays($order->customer);

        return $this->payments->link($order, "Logo animado {$order->folio}");
    }

    public static function paymentText(LogoOrder $order): string
    {
        return PaymentText::for($order)
            ."\n\nCon tu pago te mando por aquí los dos videos sin marca de agua: cuadrado y vertical.";
    }

    /**
     * The customer sent a transfer's receipt: whoever charges looks for the deposit.
     */
    public function tellReceipt(LogoOrder $order): void
    {
        $this->tellProvider($order, 'Llegó el comprobante de una transferencia de un logo animado. Busca el depósito en tu banco antes de marcar el pago');
    }

    /**
     * Record the payment once and ask for the clean videos. An online one that no logo is waiting for
     * is for a person to see.
     */
    public function markPaid(LogoOrder $order, string $via, ?string $reference = null): bool
    {
        [$paid, $unexpected] = DB::transaction(function () use ($order, $via, $reference): array {
            $online = $via === LogoOrder::VIA_MERCADO_PAGO;
            $current = LogoOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($current->paid_at !== null) {
                return [false, $online && $current->payment_reference !== $reference];
            }
            // An online payment may arrive after the order was cancelled: it goes on if the logo is still here.
            $revives = $online && $current->status === LogoOrderStatus::Cancelled && $current->accepted_at !== null && $current->files_deleted_at === null;
            if ($current->status !== LogoOrderStatus::Chosen && ! $revives) {
                return [false, $online];
            }
            $current->update(['status' => LogoOrderStatus::Paid, 'paid_at' => now(), 'paid_via' => $via, 'payment_reference' => $reference]);
            $this->request($current, $current->animation, final: true);

            return [true, false];
        });
        $order->refresh();

        if ($paid) {
            $this->write($order, "Recibimos tu pago del logo *{$order->folio}*. Te mando tus videos por aquí en unos minutos. Si tardo, escríbeme: ¿cómo vas?", Sticker::Paid);
            if ($via === LogoOrder::VIA_MERCADO_PAGO) {
                $this->tellProvider($order, 'Pagaron en línea un logo animado, los videos salen solos');
            }
        } elseif ($unexpected) {
            $this->tellProvider($order, "Llegó un pago en línea ({$reference}) de un logo ya pagado o cancelado. Revísalo en Mercado Pago");
        }

        return $paid;
    }

    /**
     * Make the paid videos again, after a person saw they came out wrong.
     */
    public function remake(LogoOrder $order): bool
    {
        if ($order->status !== LogoOrderStatus::Paid || $order->files_deleted_at !== null || $order->renders()->whereIn('status', LogoRenderStatus::pending())->exists()) {
            return false;
        }
        $this->request($order, $order->animation, final: true);

        return true;
    }

    public function cancel(LogoOrder $order): void
    {
        // One the worker already has ends by itself, and nobody hears about it.
        $order->renders()->where('status', LogoRenderStatus::Queued)->delete();
        $order->update(['status' => LogoOrderStatus::Cancelled]);
    }

    /**
     * Hand the oldest pending render to the worker, or null when there is none.
     */
    public function take(): ?LogoRender
    {
        while (true) {
            $render = LogoRender::query()
                ->where(fn ($query) => $query
                    ->where('status', LogoRenderStatus::Queued)
                    ->orWhere(fn ($query) => $query->where('status', LogoRenderStatus::Taken)->where('taken_at', '<=', now()->subMinutes(self::TAKEN_MINUTES))))
                ->with('order.business')
                ->orderBy('id')
                ->first();
            if ($render === null) {
                return null;
            }
            if ($render->attempts >= self::MAX_ATTEMPTS) {
                $this->finish($render, LogoRenderStatus::Review, 'No se terminó en '.self::MAX_ATTEMPTS.' intentos.');

                continue;
            }

            // Only if nobody took it since we read it (SQLite has no row locks).
            $taken = LogoRender::query()
                ->whereKey($render->id)
                ->where('status', $render->status)
                ->where('attempts', $render->attempts)
                ->update(['status' => LogoRenderStatus::Taken, 'taken_at' => now(), 'attempts' => $render->attempts + 1]);
            if ($taken === 1) {
                return $render->refresh();
            }
        }
    }

    public function logo(LogoRender $render): ?string
    {
        return Storage::disk(config('printing.disk'))->get($render->order->logo_path);
    }

    /**
     * Keep the video in one of its formats; sending it again replaces the one before.
     */
    public function keepVideo(LogoRender $render, string $mp4, string $format = 'cuadrado'): void
    {
        $disk = Storage::disk(config('printing.disk'));
        $column = $format === 'vertical' ? 'vertical_path' : 'video_path';
        $old = $render->{$column};
        $path = $render->order->storageDir().'/'.Str::uuid().'.mp4';
        $disk->put($path, $mp4);
        $render->update([$column => $path]);
        if ($old !== null) {
            $disk->delete($old);
        }
    }

    /**
     * Close a render. False when it was already closed, so a repeated report does nothing.
     */
    public function finish(LogoRender $render, LogoRenderStatus $status, ?string $message = null): bool
    {
        if ($status === LogoRenderStatus::Done && ! $render->hasVideos()) {
            $status = LogoRenderStatus::Review;
            $message = 'Se reportó lista, pero no llegó el video.';
        }
        if ($render->is_final && $status === LogoRenderStatus::Failed) {
            // Already paid: the customer is not the one to solve it.
            $status = LogoRenderStatus::Review;
        } elseif ($render->is_final && $status === LogoRenderStatus::Review && $render->hasVideos() && $this->wasAccepted($render, $message)) {
            $status = LogoRenderStatus::Done;
        }
        $closed = LogoRender::query()
            ->whereKey($render->id)
            ->whereIn('status', LogoRenderStatus::pending())
            ->update(['status' => $status, 'message' => $message !== null ? Str::limit($message, 480) : null, 'finished_at' => now()]);
        $render->refresh();
        if ($closed !== 1) {
            return false;
        }

        if ($status === LogoRenderStatus::Review) {
            $this->tell($render->order->provider, ($render->is_final ? "Un logo pagado necesita que lo revises\nFolio {$render->order->folio}" : "Un logo animado necesita que lo revises\nMuestra {$render->id}")
                .", {$render->animation->label()}\n{$render->message}\n\n".$render->order->provider->url('/print/logos'));
        }
        $this->tellCustomer($render);

        return true;
    }

    /**
     * What a person decided about a video in review: send it, or say why not. False when it cannot be
     * done: a paid one is never rejected, it is made again.
     */
    public function resolve(LogoRender $render, ?string $rejection): bool
    {
        if ($render->status !== LogoRenderStatus::Review || ($rejection === null ? ! $render->hasVideos() : $render->is_final)) {
            return false;
        }
        $render->update([
            'status' => $rejection === null ? LogoRenderStatus::Done : LogoRenderStatus::Failed,
            'message' => $rejection ?? $render->message,
            'told_at' => null,
        ]);
        $this->tellCustomer($render);

        return true;
    }

    /**
     * A notice from the worker for whoever runs the service. False when nobody got it.
     */
    public function notifyOwner(string $text): bool
    {
        $business = Business::firstWhere('subdomain', config('logos.business'));

        return $business !== null && $this->tell($business, $text);
    }

    public function deleteFiles(LogoOrder $order): void
    {
        Storage::disk(config('printing.disk'))->deleteDirectory($order->storageDir());
        $order->update(['files_deleted_at' => now()]);
    }

    private function tellCustomer(LogoRender $render): void
    {
        if ($render->order->customer_id !== null) {
            TellLogoResult::dispatch($render->id)->onQueue(config('whatsapp.queue'));
        }
    }

    /**
     * The same warning its sample had, which a person and the customer already accepted.
     */
    private function wasAccepted(LogoRender $final, ?string $message): bool
    {
        return $message !== null && $final->order->renders()
            ->where('is_final', false)
            ->where('status', LogoRenderStatus::Done)
            ->where('animation', $final->animation)
            ->where('message', Str::limit($message, 480))
            ->exists();
    }

    private function write(LogoOrder $order, string $text, ?Sticker $sticker = null): void
    {
        if ($order->customer !== null && $this->whatsApp->withinServiceWindow($order->business, $order->customer)) {
            $this->whatsApp->sendText($order->business, $order->customer, $text);
            if ($sticker !== null) {
                $this->stickers->send($order->business, $order->customer, $sticker);
            }
        }
    }

    private function tellProvider(LogoOrder $order, string $title): void
    {
        $this->tell($order->provider, "{$title}\nFolio {$order->folio} · {$order->animation?->label()} · ".OrderQuote::money((float) $order->price)
            .($order->business_id !== $order->provider_id ? "\nPedido en {$order->business->name}" : '')
            ."\n\n".$order->provider->url('/print/logos'));
    }

    private function tell(Business $business, string $text): bool
    {
        $sent = false;
        foreach ($business->telegram_chat_ids ?? [] as $chat) {
            $sent = $this->telegram->send($chat, $text) || $sent;
        }

        return $sent;
    }

    /**
     * What the file really is, whatever its name says.
     */
    private static function mime(string $contents): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: '';
        if (isset(self::EXTENSIONS[$mime])) {
            return $mime;
        }

        // An SVG that starts with comments or a DOCTYPE is reported as XML, HTML or text.
        return (str_starts_with($mime, 'text/') || $mime === 'application/xml') && preg_match('/<(?:[\w-]+:)?svg[\s>]/i', substr($contents, 0, 4096)) === 1
            ? 'image/svg+xml'
            : null;
    }
}
