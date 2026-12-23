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
 * numbered picture and takes it or asks for more; several can be chosen writing
 * their numbers. Each one joins their order as a photo. Remembers the search for
 * a day (no table needed).
 */
class ImageSearchConversation
{
    /** Id of the greeting's button. */
    public const BUTTON = 'image';

    private const STATE_HOURS = 24;

    /** Pictures sent with "Ver más". */
    private const MORE = 3;

    /** WhatsApp may deliver messages sent together in any order. */
    private const BETWEEN_PICTURES_SECONDS = 1;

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
     * Option numbers written by the customer: "2 y 5", "1, 3, 4", "la 6", "1-4", "de la 1 a la 4". Null when it is not that.
     *
     * @return list<int>|null
     */
    public static function numbers(string $input): ?array
    {
        $text = Str::of($input)->lower()->ascii()
            ->replaceMatches('/\b(la|las|el|los|del|de|y|e|imagen|imagenes|numero|numeros|quiero|dame|porfa|por favor)\b/', ' ')
            // "1-4", "1 a 4", "1 al 4": every number between them.
            ->replaceMatches('/\b(\d{1,2})\s*(?:-|–|—|\b(?:a|al|hasta)\b)\s*(\d{1,2})\b/u', fn (array $range): string => implode(' ', range((int) $range[1], (int) $range[2])))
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
     * "Ver más", "otra", "¿tienes otras?" written instead of tapping the button.
     */
    public static function wantsMore(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()
            ->replaceMatches('/\b(ver|buscar|busca|quiero|dame|mandame|manda|muestrame|tienes|hay|una|unas|imagen|imagenes|porfa|por favor)\b/', ' ')
            ->replaceMatches('/[^a-z ]/', ' ')
            ->squish()
            ->toString();

        return in_array($text, ['mas', 'otra', 'otras', 'otra mas', 'otras mas'], true);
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
        } elseif (! $orderIsQuoting && isset($state['options']) && self::wantsMore($input)) {
            $this->search($business, $customer, '', more: true);
        } elseif (! $orderIsQuoting && isset($state['options']) && self::wantsAll($input)) {
            $this->chooseAll($business, $customer);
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

    /**
     * One big picture first; "Ver más" sends the next ones, each in its own
     * message. The numbers go on, so the earlier ones can still be chosen.
     */
    private function search(Business $business, Customer $customer, string $text, bool $more = false): void
    {
        $state = $more ? $this->state($customer) : [];
        $query = $more ? (string) ($state['query'] ?? '') : ImageBank::topic($text);
        $shown = $state['shown'] ?? [];
        $options = $state['options'] ?? [];
        $wanted = $more ? self::MORE : 1;
        if (! $more) {
            CustomerSearch::record($business, $customer, CustomerSearch::IMAGE, $query);
        }

        // Found before and not shown yet; only when they run out is there another search.
        $waiting = array_values(array_filter(array_map($this->bank->choice(...), $state['waiting'] ?? [])));
        if (count($waiting) < $wanted) {
            try {
                $waiting = [...$waiting, ...$this->bank->search($business, $query, 'all', [...$shown, ...array_column($waiting, 'key')], mostChosenFirst: true)];
            } catch (PixabayUnavailable) {
                if ($waiting === []) {
                    $this->whatsApp->sendText($business, $customer, 'Ahorita no pude buscar imágenes. Intenta en un rato, o mándame tu imagen'.($business->showsPrices() ? ' y te digo cuánto cuesta.' : ' para imprimirla.'));

                    return;
                }
            }
        }

        if ($waiting === []) {
            $this->remember($customer, ['awaiting' => true, 'query' => $query, 'shown' => $shown, 'options' => $options, 'waiting' => []]);
            $this->whatsApp->sendText($business, $customer, $more
                ? "Ya no tengo más imágenes de «{$query}». Escribe otras palabras para buscar algo distinto."
                : "No encontré imágenes de «{$query}». Escribe otras palabras, por ejemplo más sencillas.");

            return;
        }

        $pictures = [];
        $number = count($options);
        while (count($pictures) < $wanted && $waiting !== []) {
            $choice = array_shift($waiting);
            try {
                $pictures[$number + 1] = [$choice->key, $this->whatsApp->uploadMedia($business, $this->sheet->render($choice, $number + 1), 'imagen.jpg', 'image/jpeg')];
                $options[++$number] = $choice->key;
            } catch (MediaRejected) {
                // That one does not open: the next one takes its place.
            } catch (RequestException) {
                array_unshift($waiting, $choice);
                break;
            }
            $shown[] = $choice->key;
        }
        $this->remember($customer, [
            'awaiting' => false,
            'query' => $query,
            'shown' => array_values(array_unique($shown)),
            'options' => $options,
            'waiting' => array_column($waiting, 'key'),
            'taken' => $state['taken'] ?? [],
            // What each picture was found with, also those of earlier searches.
            'queries' => [...($this->state($customer)['queries'] ?? []), ...array_fill_keys(array_values($options), $query)],
        ]);
        if ($pictures === []) {
            $this->whatsApp->sendText($business, $customer, 'No pude mostrarte las imágenes. Intenta otra vez en un momento.');

            return;
        }

        KeepShownImages::dispatch($query, 'all', array_column($pictures, 0))->delay(now()->addSeconds(self::KEEP_DELAY_SECONDS));

        $offersTopics = $business->offersTo(Business::ACTIVITY_TOPICS, $customer);
        $last = array_key_last($pictures);
        foreach ($pictures as $number => [$key, $mediaId]) {
            // The key goes in the button: it still works after searching for something else.
            $buttons = ["img:{$key}" => $more ? "Quiero la {$number}" : 'Quiero esta'];
            if ($number === $last) {
                $buttons['img:more'] = 'Ver más';
                $buttons += $offersTopics ? ['img:sheet' => 'Monografía con texto'] : ['img:new' => 'Otra búsqueda'];
            }
            $this->whatsApp->sendButtons($business, $customer, match (true) {
                ! $more => "Encontré esta de «{$query}». Si quieres ver otras, toca Ver más.",
                $number === $last => "Imagen {$number}. Si quieres varias, escribe sus números, por ejemplo: 1 y {$number}, o 1-{$number} para todas.",
                default => "Imagen {$number}",
            }, $buttons, $mediaId, $number === $last && $offersTopics ? 'Para buscar otra cosa, escribe: imagen de…' : null);
            if ($number !== $last) {
                Sleep::for(self::BETWEEN_PICTURES_SECONDS)->seconds();
            }
        }
    }

    private function chooseFromList(Business $business, Customer $customer, string $choice): void
    {
        // The button under a picture.
        if (preg_match('/^[bpw]\d+$/', $choice) === 1) {
            $this->take($business, $customer, [$choice]);

            return;
        }
        match ($choice) {
            'all' => $this->chooseAll($business, $customer),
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
                ? 'Solo te mandé una: escribe 1 para imprimirla, o toca Ver más.'
                : 'Escribe números del 1 al '.count($options).', por ejemplo: 1 y 2.');

            return;
        }

        $this->take($business, $customer, array_map(fn (int $number): string => $options[$number], $valid));
    }

    /**
     * Every image shown, without repeating the ones already taken one by one.
     */
    private function chooseAll(Business $business, Customer $customer): void
    {
        $state = $this->state($customer);
        $options = $state['options'] ?? [];
        $left = array_diff($options, $state['taken'] ?? []);
        $this->choose($business, $customer, array_keys($left !== [] ? $left : $options));
    }

    /**
     * @param  list<string>  $keys
     */
    private function take(Business $business, Customer $customer, array $keys): void
    {
        $state = $this->state($customer);
        $options = $state['options'] ?? [];
        $queries = $state['queries'] ?? [];

        $added = [];
        foreach ($keys as $key) {
            $number = array_search($key, $options, true);
            $query = $queries[$key] ?? null;
            try {
                $image = $this->bank->take($business, $key, Channel::WhatsApp, $query);
                $this->collector->addBankImage($business, $customer, $image, ($query ?? 'imagen').'.jpg');
                $added[$key] = $number;
            } catch (MediaRejected $e) {
                $this->whatsApp->sendText($business, $customer, ($number === false ? 'Esa imagen' : "La imagen {$number}").": {$e->getMessage()}");
            }
        }
        if ($added === []) {
            return;
        }
        $this->remember($customer, ['taken' => array_values(array_unique([...($state['taken'] ?? []), ...array_keys($added)]))]);

        $numbers = array_values($added);
        $which = match (true) {
            count($numbers) === 1 => $numbers[0] === false ? 'esa imagen' : "la imagen {$numbers[0]}",
            count($numbers) === count($options) => 'las '.count($numbers).' imágenes',
            default => 'las imágenes '.implode(', ', array_slice($numbers, 0, -1)).' y '.end($numbers),
        };
        $this->whatsApp->sendText($business, $customer, "Listo, agregué {$which} a tu pedido. Si quieres más, escribe sus números; si no, enseguida ".($business->showsPrices() ? 'te digo cuánto cuesta.' : 'te mando cómo queda.'));
    }

    /**
     * @return array{awaiting?: bool, query?: string, shown?: list<string>, options?: array<int, string>, waiting?: list<string>, taken?: list<string>, queries?: array<string, string>}
     */
    private function state(Customer $customer): array
    {
        return Cache::get("image-search:{$customer->id}", []);
    }

    /**
     * @param  array{awaiting?: bool, query?: string, shown?: list<string>, options?: array<int, string>, waiting?: list<string>, taken?: list<string>, queries?: array<string, string>}  $state
     */
    private function remember(Customer $customer, array $state): void
    {
        Cache::put("image-search:{$customer->id}", [...$this->state($customer), ...$state], now()->addHours(self::STATE_HOURS));
    }
}
