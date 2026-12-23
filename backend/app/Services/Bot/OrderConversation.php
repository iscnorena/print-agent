<?php

namespace App\Services\Bot;

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\PrintJobStatus;
use App\Enums\Sticker;
use App\Jobs\NotifyShopOfOrder;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\Order;
use App\Services\Documents\ImageSheetComposer;
use App\Services\Orders\OrderPreview;
use App\Services\Orders\OrderPricer;
use App\Services\Orders\OrderQuote;
use App\Services\Orders\OrderSubmission;
use App\Services\Orders\QuoteLine;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Str;
use Throwable;

/**
 * The WhatsApp questions for an order: photos per sheet, color and copies,
 * then a preview with the price to confirm, change or cancel.
 */
class OrderConversation
{
    /** Photos per sheet offered in the list. */
    public const SHEET_OPTIONS = [1, 2, 4, 6, 9, 10];

    public const MAX_IMAGES_PER_SHEET = 20;

    public const MAX_COPIES = 100;

    /** A pickup shop chosen this long ago or less needs no "¿Lo recoges en…?" again. */
    public const PICKUP_REMEMBER_HOURS = 24;

    public const PAPERS = [
        'opalina' => 'Opalina',
        'fotografico' => 'Papel fotográfico',
        'sticker' => 'Papel sticker',
    ];

    public function __construct(
        private WhatsAppClient $whatsApp,
        private OrderPricer $pricer,
        private OrderPreview $preview,
        private OrderSubmission $submission,
        private PickupQuestion $pickup,
        private Stickers $stickers,
    ) {}

    /**
     * Files stopped arriving: say what was received and ask what is still missing.
     * Answers given before more files arrived are kept.
     */
    public function start(Order $order): void
    {
        $order->update(['status' => OrderStatus::Quoting, 'summarized_at' => now()]);
        $this->say($order, self::filesReceived($order));
        $this->askNext($order);
    }

    /**
     * Before WhatsApp's 24-hour window closes: ask whether they are still there
     * and repeat the pending question, so one tap reopens the window.
     */
    public function remind(Order $order): void
    {
        $hours = max(1, config('whatsapp.abandon_after_hours') - config('whatsapp.remind_after_hours'));
        $within = $hours === 1 ? 'la próxima hora' : "las próximas {$hours} horas";
        $this->say($order, "Hola, ¿sigues ahí? Tu pedido está esperando tu respuesta. Si no me contestas en {$within}, lo daré de baja.");

        $order->step === null ? $this->askNext($order) : $this->ask($order, $order->step);
    }

    /**
     * An abandoned order whose files are still kept: the customer wrote again.
     * A tapped button answers the pending question; anything else repeats it.
     */
    public function resume(Order $order, string $input): void
    {
        $order->update(['status' => OrderStatus::Quoting, 'abandoned_at' => null, 'reminded_at' => null]);

        if ($order->step !== null && str_contains($input, ':')) {
            $this->handle($order, $input);

            return;
        }

        $this->say($order, 'Retomé tu pedido pendiente.');
        $order->step === null ? $this->start($order) : $this->ask($order, $order->step);
    }

    /**
     * The customer answered: a button or list id, or what they typed.
     */
    public function handle(Order $order, string $input): void
    {
        $id = trim($input);
        $text = self::normalize($input);
        $number = preg_match('/^\d{1,3}$/', $text) === 1 ? (int) $text : null;

        if (self::wantsToCancel($input)) {
            $this->cancel($order);

            return;
        }

        match ($order->step) {
            OrderStep::ImagesPerSheet, OrderStep::ImagesPerSheetOther => $this->answerImagesPerSheet($order, $id, $number),
            OrderStep::Color => $this->answerColor($order, $id, $text),
            OrderStep::Copies, OrderStep::CopiesOther => $this->answerCopies($order, $id, $number),
            OrderStep::Review => $this->answerReview($order, $id, $text),
            OrderStep::Change => $this->answerChange($order, $id),
            OrderStep::Paper => $this->answerPaper($order, $id),
            OrderStep::Pickup => $this->answerPickup($order, $id),
            null => $this->askNext($order),
        };
    }

    /**
     * Only photos, several per sheet: the copies are how many of each photo
     * (invitations), not how many times the sheets print.
     */
    private static function copiesOfEachPhoto(Order $order): bool
    {
        return $order->files->every(fn ($file): bool => $file->kind === OrderFileKind::Image)
            && $order->images_per_sheet !== null
            && ImageSheetComposer::copiesOnSheets($order->images_per_sheet);
    }

    public static function wantsToCancel(string $input): bool
    {
        return trim($input) === 'review:cancel'
            || in_array(self::normalize($input), ['cancelar', 'cancela', 'cancel', 'salir'], true);
    }

    private static function normalize(string $input): string
    {
        return Str::of($input)->lower()->ascii()->squish()->toString();
    }

    public static function filesReceived(Order $order): string
    {
        $count = $order->files->count();
        $lines = collect($order->filesSummary())->map(fn (string $line): string => "• {$line}")->implode("\n");

        return ($count === 1 ? "Recibí tu archivo:\n" : "Recibí {$count} archivos para un solo pedido:\n").$lines;
    }

    private function answerImagesPerSheet(Order $order, string $id, ?int $number): void
    {
        if ($id === 'sheet:other') {
            $this->ask($order, OrderStep::ImagesPerSheetOther);

            return;
        }

        $value = preg_match('/^sheet:(\d+)$/', $id, $match) === 1 ? (int) $match[1] : $number;

        if ($value === null || $value < 1 || $value > self::MAX_IMAGES_PER_SHEET) {
            $this->say($order, 'Escribe cuántas fotos quieres por hoja, del 1 al '.self::MAX_IMAGES_PER_SHEET.'.');

            return;
        }

        $order->update(['images_per_sheet' => $value]);
        $this->askNext($order);
    }

    private function answerColor(Order $order, string $id, string $text): void
    {
        // Button ids first: "color:0" contains the word "color".
        $color = match (true) {
            $id === 'color:1' => true,
            $id === 'color:0' => false,
            str_contains($text, 'negro'), in_array($text, ['b/n', 'bn', 'byn'], true) => false,
            str_contains($text, 'color') => true,
            default => null,
        };

        if ($color === null) {
            $this->ask($order, OrderStep::Color);

            return;
        }

        $order->update(['color' => $color]);
        $this->askNext($order);
    }

    private function answerCopies(Order $order, string $id, ?int $number): void
    {
        if ($id === 'copies:other') {
            $this->ask($order, OrderStep::CopiesOther);

            return;
        }

        $value = preg_match('/^copies:(\d+)$/', $id, $match) === 1 ? (int) $match[1] : $number;

        if ($value === null || $value < 1 || $value > self::MAX_COPIES) {
            $this->say($order, 'Escribe cuántas copias quieres, del 1 al '.self::MAX_COPIES.'.');

            return;
        }

        $order->update(['copies' => $value]);
        $this->askNext($order);
    }

    private function answerReview(Order $order, string $id, string $text): void
    {
        match (true) {
            $id === 'review:confirm', in_array($text, ['confirmar', 'confirmo', 'si', 'ok', 'va'], true) => $this->confirm($order),
            $id === 'review:change', $text === 'cambiar' => $this->ask($order, OrderStep::Change),
            default => $this->whatsApp->sendButtons($order->business, $order->customer, '¿Confirmas tu pedido?', self::reviewButtons()),
        };
    }

    private function answerChange(Order $order, string $id): void
    {
        match ($id) {
            'change:sheet' => $this->reask($order, ['images_per_sheet' => null]),
            'change:color' => $this->reask($order, ['color' => null]),
            'change:copies' => $this->reask($order, ['copies' => null]),
            'change:paper' => $this->ask($order, OrderStep::Paper),
            'change:pickup' => $this->answerPickup($order->setAttribute('step', OrderStep::Pickup), PickupQuestion::OTHER),
            'change:back' => $this->ask($order, OrderStep::Review),
            default => $this->ask($order, OrderStep::Change),
        };
    }

    private function answerPaper(Order $order, string $id): void
    {
        $key = Str::after($id, 'paper:');

        if ($id !== 'paper:normal' && ! isset(self::PAPERS[$key])) {
            $this->ask($order, OrderStep::Paper);

            return;
        }

        $order->update(['paper_note' => self::PAPERS[$key] ?? null]);
        $this->ask($order, OrderStep::Review);
    }

    /**
     * Where the customer picks up: the order moves to that shop, which may change its price.
     */
    private function answerPickup(Order $order, string $id): void
    {
        $host = $order->business->sender();
        $customer = $order->customer;

        if ($id === PickupQuestion::OTHER) {
            $order->update(['step' => OrderStep::Pickup]);
            $this->pickup->ask($host, $customer, '¿En qué papelería lo vas a recoger?');

            return;
        }

        $shop = $id === PickupQuestion::KEEP ? $customer->shopFor($host) : PickupQuestion::chosen($host, $id);
        if ($shop === null) {
            $this->ask($order, OrderStep::Pickup);

            return;
        }

        $customer->choosePickup($host, $shop);
        $this->moveTo($order, $shop);
        $this->askNext($order);
    }

    /**
     * "Cambiar papelería" in the middle of an order: its own question, then the order goes on.
     */
    public function changePickup(Order $order): void
    {
        $this->answerPickup($order, PickupQuestion::OTHER);
    }

    /**
     * The customer named the shop outside the order's questions: the order goes there
     * too. One being asked about goes on with its next question, or the quote again,
     * because the price may be another.
     *
     * @return bool whether the customer was asked something
     */
    public function pickUpAt(Order $order, Business $shop): bool
    {
        $asked = $order->status === OrderStatus::Quoting && ($order->business_id !== $shop->id || $order->step === OrderStep::Pickup);
        $this->moveTo($order, $shop);
        if ($asked) {
            $order->update(['last_message_at' => now()]);
            $this->askNext($order);
        }

        return $asked;
    }

    /**
     * The order goes to the shop where it is picked up, with its counter.
     */
    private function moveTo(Order $order, Business $shop): void
    {
        if ($order->business_id === $shop->id) {
            return;
        }

        $location = $shop->locationForCustomerUploads();
        if ($location === null) {
            logger()->warning('Bot: the chosen shop has no location; the order stays where it was', ['order_id' => $order->id, 'business_id' => $shop->id]);

            return;
        }

        $order->update(['business_id' => $shop->id, 'location_id' => $location->id, 'images_pdf_path' => null]);
        $order->setRelation('business', $shop)->setRelation('location', $location);
    }

    /**
     * A bot that serves other shops asks where the order is picked up: a new
     * customer chooses, one who picked up at another shop before confirms it.
     */
    private static function asksPickup(Order $order): bool
    {
        $host = $order->business->sender();
        $customer = $order->customer;

        if ($customer->needsPickupChoice($host)) {
            return true;
        }

        return $customer->shopFor($host)->id !== $host->id
            && ($customer->pickup_chosen_at === null
                || $customer->pickup_chosen_at->lt($order->created_at->copy()->subHours(self::PICKUP_REMEMBER_HOURS)));
    }

    /**
     * Forget one answer and ask it again (from "Cambiar").
     *
     * @param  array<string, null>  $attributes
     */
    private function reask(Order $order, array $attributes): void
    {
        $order->update($attributes);
        $this->askNext($order);
    }

    /**
     * Ask the first question still unanswered, or show the quote when all are.
     */
    private function askNext(Order $order): void
    {
        if ($order->color === null && ! $order->location->supportsColor()) {
            $order->update(['color' => false]);
        }

        $step = match (true) {
            self::asksPickup($order) => OrderStep::Pickup,
            $order->hasImages() && $order->images_per_sheet === null => OrderStep::ImagesPerSheet,
            $order->color === null => OrderStep::Color,
            $order->copies === null => OrderStep::Copies,
            default => OrderStep::Review,
        };

        $this->ask($order, $step);
    }

    private function ask(Order $order, OrderStep $step): void
    {
        $order->update(['step' => $step]);
        $business = $order->business;
        $customer = $order->customer;

        match ($step) {
            OrderStep::ImagesPerSheet => $this->whatsApp->sendList($business, $customer, '¿Cuántas fotos quieres por hoja?', 'Elegir', [
                ...collect(self::SHEET_OPTIONS)->mapWithKeys(fn (int $n): array => ["sheet:{$n}" => $n === 1 ? '1 por hoja (completa)' : "{$n} por hoja"])->all(),
                'sheet:other' => 'Otra cantidad',
            ]),
            OrderStep::ImagesPerSheetOther => $this->say($order, 'Escribe cuántas fotos quieres por hoja, del 1 al '.self::MAX_IMAGES_PER_SHEET.'.'),
            OrderStep::Color => $this->whatsApp->sendButtons($business, $customer, '¿En blanco y negro o a color?', ['color:0' => 'Blanco y negro', 'color:1' => 'Color']),
            OrderStep::Copies => self::copiesOfEachPhoto($order)
                ? $this->whatsApp->sendButtons($business, $customer, '¿Cuántas quieres de cada foto? Por ejemplo, 10 invitaciones.', ['copies:1' => '1 de cada una', 'copies:2' => '2 de cada una', 'copies:other' => 'Otra cantidad'])
                : $this->whatsApp->sendButtons($business, $customer, '¿Cuántas copias quieres?', ['copies:1' => '1 copia', 'copies:2' => '2 copias', 'copies:other' => 'Otra cantidad']),
            OrderStep::CopiesOther => $this->say($order, self::copiesOfEachPhoto($order)
                ? 'Escribe cuántas quieres de cada foto, del 1 al '.self::MAX_COPIES.'.'
                : 'Escribe cuántas copias quieres, del 1 al '.self::MAX_COPIES.'.'),
            OrderStep::Review => $this->review($order),
            OrderStep::Pickup => $customer->shopFor($business->sender())->id !== $business->sender()->id
                ? $this->pickup->confirm($customer->shopFor($business->sender()), $customer)
                : $this->pickup->ask($business->sender(), $customer, '¿En qué papelería vas a recoger tu pedido?'),
            OrderStep::Change => $this->whatsApp->sendList($business, $customer, '¿Qué quieres cambiar?', 'Elegir', array_filter([
                'change:sheet' => $order->hasImages() ? 'Fotos por hoja' : null,
                'change:color' => $order->location->supportsColor() ? 'Color o blanco y negro' : null,
                'change:copies' => 'Copias',
                'change:paper' => 'Papel especial',
                'change:pickup' => $business->sender()->servesOtherShops() ? 'Papelería' : null,
                'change:back' => 'Nada, regresar',
            ])),
            OrderStep::Paper => $this->whatsApp->sendList($business, $customer, '¿En qué papel?'.($business->showsPrices() ? ' El papel especial se cobra aparte en la papelería.' : ''), 'Elegir', [
                'paper:normal' => 'Papel normal',
                ...collect(self::PAPERS)->mapWithKeys(fn (string $label, string $key): array => ["paper:{$key}" => $label])->all(),
            ]),
        };
    }

    /**
     * The quote with a preview image and Confirmar / Cambiar / Cancelar.
     */
    private function review(Order $order): void
    {
        $order->load('files');
        $this->pricer->prepareImages($order);
        $quote = $this->pricer->quote($order);
        $order->update(['total' => $quote->total()]);

        $mediaId = null;
        try {
            $mediaId = $this->whatsApp->uploadMedia($order->business, $this->preview->render($order, $this->pricer), 'vista-previa.jpg', 'image/jpeg');
        } catch (Throwable $e) {
            logger()->warning('WhatsApp: preview could not be sent', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        $this->whatsApp->sendButtons(
            $order->business,
            $order->customer,
            self::quoteText($order, $quote),
            self::reviewButtons(),
            $mediaId,
            $order->business->showsPrices() ? 'Precio en papel normal; el papel especial se cobra aparte.' : 'El precio te lo dan en la papelería.',
        );
    }

    public static function quoteText(Order $order, OrderQuote $quote): string
    {
        $prices = $order->business->showsPrices();
        $lines = collect($quote->lines)
            ->map(fn (QuoteLine $line): string => '• '.$line->describe().($prices ? ' — '.OrderQuote::money($line->total()) : ''))
            ->implode("\n");

        $options = ($order->color ? 'Color' : 'Blanco y negro').' · '.($quote->copies === 1 ? '1 copia' : "{$quote->copies} copias");
        $paper = $order->paper_note !== null ? "\nPapel: {$order->paper_note}".($prices ? ' (se cobra aparte en la papelería)' : '') : '';
        $converted = $order->hasDocuments()
            ? "\n\nRevisa la vista previa: al pasar Word, Excel, PowerPoint o Publisher a PDF algo puede moverse. Si ves algo raro, mándalo en PDF."
            : '';

        $oficio = match (true) {
            ! $order->hasOficio() => '',
            $prices => "\n\nMandaste un archivo tamaño oficio: el precio es en papel oficio. Al recogerlo eliges: en papel oficio o, más chico y más barato, en hoja carta.",
            default => "\n\nMandaste un archivo tamaño oficio. Al recogerlo eliges: en papel oficio o, más chico, en hoja carta.",
        };
        $total = $prices
            ? '*Total: '.OrderQuote::money($quote->total()).'*'
            : 'Lo recoges en '.$order->business->pickupPlace().'; ahí te dan el precio.';

        return "{$lines}\n{$options}{$paper}\n\n{$total}".$converted.$oficio.self::blurryWarning($order);
    }

    /**
     * Photos too small for the chosen size: say it before they pay for a blurry print.
     */
    public static function blurryWarning(Order $order): string
    {
        $count = $order->lowResolutionImages();
        if ($count === 0) {
            return '';
        }

        $size = $order->images_per_sheet === 1 ? 'hoja completa' : "{$order->images_per_sheet} por hoja";
        $which = $count === 1
            ? ($order->files->where('kind', OrderFileKind::Image)->count() === 1 ? 'Tu foto tiene' : '1 foto tiene')
            : "{$count} fotos tienen";

        return "\n\n⚠️ {$which} poca resolución para {$size} y puede salir borrosa. Si quieres, en *Cambiar* elige más fotos por hoja."
            .' Para la mejor calidad, la próxima vez manda tus fotos como documento (📎 → Documento) y WhatsApp no las comprime.';
    }

    /**
     * @return array<string, string>
     */
    private static function reviewButtons(): array
    {
        return ['review:confirm' => 'Confirmar', 'review:change' => 'Cambiar', 'review:cancel' => 'Cancelar'];
    }

    private function confirm(Order $order): void
    {
        $this->submission->confirm($order);
        $order->load('printJobs');

        $queued = $order->printJobs->contains(fn ($job): bool => $job->status !== PrintJobStatus::Ready);
        $total = OrderQuote::money((float) $order->total);
        $paper = $order->paper_note !== null ? " El papel {$order->paper_note} se cobra aparte." : '';

        if (! $order->business->showsPrices()) {
            NotifyShopOfOrder::dispatch($order->id);
            $this->say($order, "Listo. Tu folio es *{$order->folio}*. Pasa a recogerlo a {$order->business->pickupPlace()}; ahí te dan el precio.".($order->paper_note !== null ? " Pediste papel {$order->paper_note}." : '').ProcessIncomingWhatsAppMessage::closedNote($order->business));
            $this->stickers->send($order->business, $order->customer, Sticker::Received);

            return;
        }

        $this->say($order, $queued
            ? "Listo. Tu folio es *{$order->folio}*. Ya lo estamos imprimiendo; total {$total}.{$paper}"
            : "Listo. Tu folio es *{$order->folio}*. Tu pedido está guardado; se imprime cuando pases a {$order->business->name}.{$paper}".ProcessIncomingWhatsAppMessage::closedNote($order->business));
        $this->stickers->send($order->business, $order->customer, Sticker::Received);
    }

    private function cancel(Order $order): void
    {
        $this->submission->cancel($order);
        $this->say($order, 'Cancelé tu pedido. Cuando quieras imprimir algo, mándame tus archivos.');
    }

    private function say(Order $order, string $text): void
    {
        $this->whatsApp->sendText($order->business, $order->customer, $text);
    }
}
