<?php

namespace App\Services\Bot;

use App\Enums\Channel;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Services\Images\ImageBank;
use App\Services\Images\ImageChoiceSheet;
use App\Services\Images\PixabayUnavailable;
use App\Services\Orders\OrderCollector;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * "Buscar imagen" by WhatsApp: the customer says what they need, gets a
 * numbered picture with a few options and picks; each one joins their order
 * as a photo. Remembers the search for a day (no table needed).
 */
class ImageSearchConversation
{
    /** Id of the greeting's button. */
    public const BUTTON = 'image';

    private const STATE_HOURS = 24;

    public function __construct(
        private ImageBank $bank,
        private ImageChoiceSheet $sheet,
        private WhatsAppClient $whatsApp,
        private OrderCollector $collector,
    ) {}

    public function available(): bool
    {
        return $this->bank->enabled();
    }

    /**
     * Words of someone asking for an image of something ("imagen del sistema solar").
     */
    public static function asksForImage(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->toString();

        return preg_match('/\b(imagen|imagenes|dibujo|dibujos|ilustracion|ilustraciones)\b/', $text) === 1 && ImageBank::words($input) !== [];
    }

    /**
     * Take the message when it belongs to an image search. False leaves it to the rest of the bot.
     */
    public function handle(Business $business, Customer $customer, string $input, bool $orderIsQuoting): bool
    {
        return match (true) {
            str_starts_with($input, 'img:') => $this->choose($business, $customer, substr($input, 4)) || true,
            $input === self::BUTTON => $this->ask($business, $customer) || true,
            (bool) ($this->state($customer)['awaiting'] ?? false) => $this->search($business, $customer, $input) || true,
            ! $orderIsQuoting && self::asksForImage($input) => $this->search($business, $customer, $input) || true,
            default => false,
        };
    }

    private function ask(Business $business, Customer $customer): bool
    {
        $this->remember($customer, ['awaiting' => true]);
        $this->whatsApp->sendText($business, $customer, '¿Qué imagen buscas? Escribe el tema, por ejemplo: aparato digestivo.');

        return true;
    }

    private function search(Business $business, Customer $customer, string $text, bool $more = false): bool
    {
        $state = $this->state($customer);
        $query = $more ? (string) ($state['query'] ?? '') : ImageBank::topic($text);
        $shown = $more ? ($state['shown'] ?? []) : [];

        try {
            $choices = $this->bank->search($business, $query, 'all', $shown);
        } catch (PixabayUnavailable) {
            $this->whatsApp->sendText($business, $customer, 'Ahorita no pude buscar imágenes. Intenta en un rato, o mándame tu imagen y te digo cuánto cuesta.');

            return true;
        }

        if ($choices === []) {
            $this->remember($customer, ['awaiting' => true, 'query' => $query, 'shown' => $shown]);
            $this->whatsApp->sendText($business, $customer, $more
                ? "Ya no tengo más imágenes de «{$query}». Escribe otras palabras para buscar algo distinto."
                : "No encontré imágenes de «{$query}». Escribe otras palabras, por ejemplo más sencillas.");

            return true;
        }

        $options = [];
        foreach ($choices as $index => $choice) {
            $options[$index + 1] = $choice->key;
        }
        $this->remember($customer, [
            'awaiting' => false,
            'query' => $query,
            'shown' => [...$shown, ...array_values($options)],
            'options' => $options,
        ]);

        try {
            $mediaId = $this->whatsApp->uploadMedia($business, $this->sheet->render($choices), 'imagenes.jpg', 'image/jpeg');
            $this->whatsApp->sendImage($business, $customer, $mediaId, "Imágenes de «{$query}»");
        } catch (MediaRejected|RequestException) {
            $this->whatsApp->sendText($business, $customer, 'No pude mostrarte las imágenes. Intenta otra vez en un momento.');

            return true;
        }

        $rows = [];
        foreach (array_keys($options) as $number) {
            $rows["img:{$number}"] = "Imagen {$number}";
        }
        $rows['img:more'] = 'Buscar más';
        $rows['img:new'] = 'Otra búsqueda';
        $this->whatsApp->sendList($business, $customer, '¿Cuál quieres imprimir? Puedes elegir varias, una por una.', 'Elegir imagen', $rows);

        return true;
    }

    private function choose(Business $business, Customer $customer, string $choice): bool
    {
        if ($choice === 'more') {
            return $this->search($business, $customer, '', more: true);
        }
        if ($choice === 'new') {
            return $this->ask($business, $customer);
        }

        $state = $this->state($customer);
        $key = $state['options'][(int) $choice] ?? null;
        if ($key === null) {
            return $this->ask($business, $customer);
        }

        try {
            $image = $this->bank->take($business, $key, Channel::WhatsApp, $state['query'] ?? null);
            $this->collector->addBankImage($business, $customer, $image, ($state['query'] ?? 'imagen').'.jpg');
        } catch (MediaRejected $e) {
            $this->whatsApp->sendText($business, $customer, $e->getMessage());

            return true;
        }

        $this->whatsApp->sendText($business, $customer, "Listo, agregué la imagen {$choice} a tu pedido. Si quieres otra, elígela de la lista; si no, enseguida te digo cuánto cuesta.");

        return true;
    }

    /**
     * @return array{awaiting?: bool, query?: string, shown?: list<string>, options?: array<int, string>}
     */
    private function state(Customer $customer): array
    {
        return Cache::get("image-search:{$customer->id}", []);
    }

    /**
     * @param  array{awaiting?: bool, query?: string, shown?: list<string>, options?: array<int, string>}  $state
     */
    private function remember(Customer $customer, array $state): void
    {
        Cache::put("image-search:{$customer->id}", [...$this->state($customer), ...$state], now()->addHours(self::STATE_HOURS));
    }
}
