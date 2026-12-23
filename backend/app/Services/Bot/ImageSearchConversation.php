<?php

namespace App\Services\Bot;

use App\Enums\Channel;
use App\Exceptions\MediaRejected;
use App\Jobs\KeepShownImages;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerSearch;
use App\Services\Images\ImageBank;
use App\Services\Images\ImageChoiceSheet;
use App\Services\Images\PixabayUnavailable;
use App\Services\Orders\OrderCollector;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * "Buscar imagen" by WhatsApp: the customer says what they need, gets a
 * numbered picture with a few options and picks one or several (from the list
 * or writing the numbers); each one joins their order as a photo. Remembers the
 * search for a day (no table needed).
 */
class ImageSearchConversation
{
    /** Id of the greeting's button. */
    public const BUTTON = 'image';

    private const STATE_HOURS = 24;

    /** WhatsApp may deliver two messages sent together in any order: the list waits for the picture. */
    private const LIST_DELAY_SECONDS = 3;

    /** The images are kept once the customer has had time to answer. */
    private const KEEP_DELAY_SECONDS = 30;

    public function __construct(
        private ImageBank $bank,
        private ImageChoiceSheet $sheet,
        private WhatsAppClient $whatsApp,
        private OrderCollector $collector,
        private TopicConversation $topics,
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
     * Option numbers written by the customer: "2 y 5", "1, 3, 4", "la 6". Null when it is not that.
     *
     * @return list<int>|null
     */
    public static function numbers(string $input): ?array
    {
        $text = Str::of($input)->lower()->ascii()
            ->replaceMatches('/\b(la|las|el|los|y|e|imagen|imagenes|numero|numeros|quiero|dame|porfa|por favor)\b/', ' ')
            ->toString();
        if (preg_match('/^[\d\s,.;+]+$/', $text) !== 1 || preg_match_all('/\d+/', $text, $matches) === 0) {
            return null;
        }

        return array_values(array_unique(array_map(intval(...), $matches[0])));
    }

    /**
     * "Todas", "las quiero todas", "todas las imágenes": every image shown.
     */
    public static function wantsAll(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()
            ->replaceMatches('/\b(las|los|y|imagen|imagenes|quiero|dame|mandame|porfa|por favor|me|gustan|sirven|de una vez)\b/', ' ')
            ->replaceMatches('/[^a-z ]/', ' ')
            ->squish()
            ->toString();

        return in_array($text, ['todas', 'todos', 'todas todas'], true);
    }

    /**
     * Take the message when it belongs to an image search. False leaves it to the rest of the bot.
     */
    public function handle(Business $business, Customer $customer, string $input, bool $orderIsQuoting): bool
    {
        $state = $this->state($customer);

        if (str_starts_with($input, 'img:')) {
            $this->chooseFromList($business, $customer, substr($input, 4));
        } elseif ($input === self::BUTTON) {
            $this->ask($business, $customer);
        } elseif ($state['awaiting'] ?? false) {
            $this->search($business, $customer, $input);
        } elseif (! $orderIsQuoting && isset($state['options']) && self::wantsAll($input)) {
            $this->choose($business, $customer, array_keys($state['options']));
        } elseif (! $orderIsQuoting && isset($state['options']) && ($numbers = self::numbers($input)) !== null) {
            $this->choose($business, $customer, $numbers);
        } elseif (! $orderIsQuoting && (self::asksForImage($input) || $this->bank->isSchoolSheet($input))) {
            $this->search($business, $customer, $input);
        } else {
            return false;
        }

        return true;
    }

    private function ask(Business $business, Customer $customer): void
    {
        $this->remember($customer, ['awaiting' => true]);
        $this->whatsApp->sendText($business, $customer, '¿Qué imagen buscas? Escribe el tema, por ejemplo: aparato digestivo.'
            .($business->offersTo(Business::ACTIVITY_TOPICS, $customer) ? ' Si quieres una hoja con texto e imagen, escribe: monografía de Benito Juárez.' : ''));
    }

    /**
     * The customer asked for something else (a monograph): their next message is not a search.
     */
    public function stopWaiting(Customer $customer): void
    {
        if ($this->state($customer)['awaiting'] ?? false) {
            $this->remember($customer, ['awaiting' => false]);
        }
    }

    private function search(Business $business, Customer $customer, string $text, bool $more = false): void
    {
        $state = $this->state($customer);
        $query = $more ? (string) ($state['query'] ?? '') : ImageBank::topic($text);
        $shown = $more ? ($state['shown'] ?? []) : [];
        if (! $more) {
            CustomerSearch::record($business, $customer, CustomerSearch::IMAGE, $query);
        }

        try {
            $choices = $this->bank->search($business, $query, 'all', $shown);
        } catch (PixabayUnavailable) {
            $this->whatsApp->sendText($business, $customer, 'Ahorita no pude buscar imágenes. Intenta en un rato, o mándame tu imagen'.($business->showsPrices() ? ' y te digo cuánto cuesta.' : ' para imprimirla.'));

            return;
        }

        if ($choices === []) {
            $this->remember($customer, ['awaiting' => true, 'query' => $query, 'shown' => $shown]);
            $this->whatsApp->sendText($business, $customer, $more
                ? "Ya no tengo más imágenes de «{$query}». Escribe otras palabras para buscar algo distinto."
                : "No encontré imágenes de «{$query}». Escribe otras palabras, por ejemplo más sencillas.");

            return;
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
            $this->whatsApp->sendImage($business, $customer, $mediaId, count($options) === 1
                ? "Encontré esta de «{$query}»."
                : "Imágenes de «{$query}». Escribe los números de las que quieras, por ejemplo: ".self::example(count($options)).'.');
        } catch (MediaRejected|RequestException) {
            $this->whatsApp->sendText($business, $customer, 'No pude mostrarte las imágenes. Intenta otra vez en un momento.');

            return;
        }

        KeepShownImages::dispatch($query, 'all', array_values($options), ! $more)->delay(now()->addSeconds(self::KEEP_DELAY_SECONDS));

        // "Todas" first, when there is more than one.
        $rows = count($options) > 1 ? ['img:all' => 'Todas las imágenes'] : [];
        foreach (array_keys($options) as $number) {
            $rows["img:{$number}"] = "Imagen {$number}";
        }
        if ($business->offersTo(Business::ACTIVITY_TOPICS, $customer)) {
            $rows['img:sheet'] = 'Monografía con texto';
        }
        $rows['img:more'] = 'Buscar más';
        $rows['img:new'] = 'Otra búsqueda';
        Sleep::for(self::LIST_DELAY_SECONDS)->seconds();
        $this->whatsApp->sendList($business, $customer, count($options) === 1
            ? 'Para imprimirla escribe 1, o elígela aquí. Si quieres otra, elige Buscar más.'
            : '¿Cuáles quieres imprimir? Escribe sus números, por ejemplo: '.self::example(count($options)).'. O elige aquí todas, o una por una.', 'Elegir imagen', $rows);
    }

    /**
     * Two numbers that are among the options.
     */
    private static function example(int $options): string
    {
        return $options < 5 ? '1 y 2' : '2 y 5';
    }

    private function chooseFromList(Business $business, Customer $customer, string $choice): void
    {
        match ($choice) {
            'all' => $this->choose($business, $customer, array_keys($this->state($customer)['options'] ?? [])),
            'more' => $this->search($business, $customer, '', more: true),
            'new' => $this->ask($business, $customer),
            'sheet' => ! $business->offersTo(Business::ACTIVITY_TOPICS, $customer) ? null : $this->topics->make($business, $customer, (string) ($this->state($customer)['query'] ?? '')),
            default => $this->choose($business, $customer, [(int) $choice]),
        };
    }

    /**
     * @param  list<int>  $numbers
     */
    private function choose(Business $business, Customer $customer, array $numbers): void
    {
        $state = $this->state($customer);
        $options = $state['options'] ?? [];
        if ($options === []) {
            $this->ask($business, $customer);

            return;
        }

        $valid = array_values(array_filter($numbers, fn (int $number): bool => isset($options[$number])));
        if ($valid === []) {
            $this->whatsApp->sendText($business, $customer, count($options) === 1
                ? 'Solo te mandé una: escribe 1 para imprimirla.'
                : 'Escribe números del 1 al '.count($options).', por ejemplo: '.self::example(count($options)).'.');

            return;
        }

        $added = [];
        foreach ($valid as $number) {
            try {
                $image = $this->bank->take($business, $options[$number], Channel::WhatsApp, $state['query'] ?? null);
                $this->collector->addBankImage($business, $customer, $image, ($state['query'] ?? 'imagen').'.jpg');
                $added[] = $number;
            } catch (MediaRejected $e) {
                $this->whatsApp->sendText($business, $customer, "La imagen {$number}: {$e->getMessage()}");
            }
        }
        if ($added === []) {
            return;
        }

        $which = match (true) {
            count($added) === 1 => "la imagen {$added[0]}",
            count($added) === count($options) => 'las '.count($added).' imágenes',
            default => 'las imágenes '.implode(', ', array_slice($added, 0, -1)).' y '.end($added),
        };
        $this->whatsApp->sendText($business, $customer, "Listo, agregué {$which} a tu pedido. Si quieres más, escribe sus números; si no, enseguida ".($business->showsPrices() ? 'te digo cuánto cuesta.' : 'te mando cómo queda.'));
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
