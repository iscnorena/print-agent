<?php

namespace App\Services\Bot;

use App\Enums\QrSource;
use App\Exceptions\MediaRejected;
use App\Jobs\AskAboutRafflePhotos;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\Customer;
use App\Services\Documents\ImageNormalizer;
use App\Services\Documents\ShopLegend;
use App\Services\Orders\OrderCollector;
use App\Services\Raffles\RaffleList;
use App\Services\Raffles\RaffleSheet;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Quiero una lista de rifa": the bot asks the prize, who it helps, the
 * ticket's price, how many numbers and the prize's photos, then adds the
 * sheets to the order as a PDF, quoted and previewed like any other file.
 * Remembers where it is for a day (no table needed).
 */
class RaffleConversation
{
    public const MAX_PHOTOS = 4;

    /** Where the photos wait until the list is made; files:purge takes the forgotten ones. */
    public const PHOTOS_DIR = 'raffles';

    private const STATE_HOURS = 24;

    /** Pixels of a photo's longer side: plenty for the few centimeters it takes. */
    private const PHOTO_PIXELS = 1200;

    private const MAX_TEXT = 60;

    private const NUMBERS = [30, 50, 100, 150, 200, 300];

    public function __construct(
        private RaffleSheet $sheet,
        private ImageNormalizer $normalizer,
        private OrderCollector $collector,
        private WhatsAppClient $whatsApp,
    ) {}

    /**
     * What someone asking for a raffle list wants: the prize, if they said it.
     * Null when it is not that.
     *
     * @return array{prize: string|null}|null
     */
    public static function asksForRaffle(string $input): ?array
    {
        $text = Str::squish($input);
        if (preg_match('/\brifas?\b/iu', $text) !== 1 || preg_match('/\b(im(a|á)gen(es)?|fotos?|dibujos?)\b/iu', $text) === 1) {
            return null;
        }
        $prize = preg_match('/\brifa\s+(con\s+causa\s+)?de\s+(?<prize>.+)$/iu', $text, $match) === 1 ? $match['prize'] : '';
        // "Rifa de 100 números" does not say the prize.
        if (preg_match('/\b(n(u|ú)meros?|boletos?|hojas?)\b/iu', $prize) === 1) {
            $prize = '';
        }

        return ['prize' => self::phrase($prize)];
    }

    /**
     * Take the message when it belongs to a raffle being made. False leaves it to the rest of the bot.
     */
    public function handle(Business $business, Customer $customer, string $input, bool $orderIsQuoting): bool
    {
        $state = $this->state($customer);
        if (str_starts_with($input, 'rf:')) {
            isset($state['step'])
                ? $this->choose($business, $customer, substr($input, 3))
                : $this->whatsApp->sendText($business, $customer, 'Esa lista de rifa ya no está a medias. Escribe «lista de rifa» para empezar otra.');

            return true;
        }

        if (! $orderIsQuoting && $business->offersTo(Business::ACTIVITY_RAFFLE, $customer) && ($asked = self::asksForRaffle($input)) !== null) {
            $this->start($business, $customer, $asked['prize']);

            return true;
        }

        if (! $this->isWaiting($customer, $orderIsQuoting)) {
            return false;
        }
        // Buttons of the order's questions.
        if (preg_match('/^[a-z]+:[\w-]+$/', $input) === 1 && ! OrderConversation::wantsToCancel($input)) {
            return false;
        }
        if (OrderConversation::wantsToCancel($input)) {
            if ($input === 'review:cancel') {
                return false;
            }
            $this->forget($customer);
            $this->whatsApp->sendText($business, $customer, 'Va, ya no hago la lista de rifa. Si quieres imprimir, mándame tus archivos o tus fotos.');

            return true;
        }
        if (self::wantsSomethingElse($input)) {
            $this->forget($customer);

            return false;
        }

        return match ($state['step']) {
            'prize' => $this->typedPrize($business, $customer, $input),
            'cause' => $this->typedCause($business, $customer, $input),
            'price' => $this->typedPrice($business, $customer, $input),
            'numbers' => $this->typedNumbers($business, $customer, $input),
            default => $this->typedAboutPhotos($business, $customer, $input),
        };
    }

    /**
     * @param  bool  $overOrder  started on purpose while the bot asked about an order: its answers come first
     */
    public function start(Business $business, Customer $customer, ?string $prize = null, bool $overOrder = false): void
    {
        $this->forget($customer);
        $this->remember($customer, ['prize' => $prize, 'overOrder' => $overOrder, 'photos' => []]);
        $this->ask($business, $customer, $prize === null ? 'prize' : 'cause', $prize === null
            ? 'Te armo la lista de números de tu rifa, lista para apuntar nombres. '
            : "Va, la lista de la rifa «{$prize}». ");
    }

    /**
     * Whether what the customer sends now is for the raffle.
     */
    public function isWaiting(Customer $customer, bool $orderIsQuoting): bool
    {
        $state = $this->state($customer);

        // While the bot asks about an order, its questions come first.
        return isset($state['step']) && (! $orderIsQuoting || ($state['overOrder'] ?? false));
    }

    /**
     * Keep a photo of the prize. The answer goes once they stop arriving.
     *
     * @throws MediaRejected when it cannot be opened (the message is for the customer)
     * @throws RequestException when Meta could not hand over the file
     */
    public function addPhoto(Customer $customer, string $mediaId): void
    {
        $photos = $this->state($customer)['photos'] ?? [];
        if (count($photos) < self::MAX_PHOTOS) {
            $info = $this->whatsApp->mediaInfo($mediaId);
            if ($info['size'] > config('whatsapp.max_media_kb') * 1024) {
                throw MediaRejected::tooLarge(config('whatsapp.max_media_kb'));
            }
            $path = self::PHOTOS_DIR."/{$customer->id}/".Str::ulid().'.jpg';
            Storage::disk(config('printing.disk'))->put($path, $this->normalizer->jpeg($this->whatsApp->download($info['url']), self::PHOTO_PIXELS));
            $this->remember($customer, ['photos' => [...$photos, $path]]);
        }

        $this->remember($customer, ['lastPhoto' => $mediaId]);
        AskAboutRafflePhotos::dispatch($customer->id, $mediaId)
            ->onQueue(config('whatsapp.queue'))
            ->delay(now()->addSeconds(config('whatsapp.collect_seconds')));
    }

    public function photosStopped(Business $business, Customer $customer, string $lastPhoto): void
    {
        $state = $this->state($customer);
        if (! isset($state['step']) || ($state['lastPhoto'] ?? null) !== $lastPhoto) {
            return; // A newer photo will answer, or the list was made already.
        }

        $this->ask($business, $customer, $state['step'], $state['step'] === 'photos' ? '' : 'Ya tengo la foto. ');
    }

    /**
     * Drop the raffle being made and its photos.
     */
    public function forget(Customer $customer): void
    {
        Storage::disk(config('printing.disk'))->deleteDirectory(self::PHOTOS_DIR."/{$customer->id}");
        Cache::forget("raffle:{$customer->id}");
    }

    private function ask(Business $business, Customer $customer, string $step, string $before = ''): void
    {
        $this->remember($customer, ['step' => $step]);
        $photos = count($this->state($customer)['photos'] ?? []);

        match ($step) {
            'prize' => $this->whatsApp->sendText($business, $customer, $before.'¿Qué se rifa? Por ejemplo: Canasta básica.'),
            'cause' => $this->whatsApp->sendButtons($business, $customer, $before.'¿A quién van a ayudar con la rifa? Escríbeme el nombre. Si no es para ayudar a alguien, toca Sin causa.', ['rf:cause:none' => 'Sin causa']),
            'price' => $this->whatsApp->sendText($business, $customer, $before.'¿Cuánto cuesta cada boleto? Por ejemplo: 50.'),
            'numbers' => $this->whatsApp->sendList($business, $customer, $before.'¿Cuántos números van a ser? Elige o escribe la cantidad.', 'Elegir cantidad', array_combine(
                array_map(fn (int $count): string => "rf:numbers:{$count}", self::NUMBERS),
                array_map(fn (int $count): string => "{$count} números", self::NUMBERS),
            )),
            default => $photos === 0
                ? $this->whatsApp->sendButtons($business, $customer, $before.'Mándame la foto del premio. Pueden ser hasta '.self::MAX_PHOTOS.', todas juntas.', ['rf:make:1' => 'Sin foto'])
                : $this->whatsApp->sendButtons($business, $customer, $before.match ($photos) {
                    1 => 'Ya tengo 1 foto. ¿Armo la lista?',
                    self::MAX_PHOTOS => 'Ya tengo '.self::MAX_PHOTOS.' fotos, que son las que caben. ¿Armo la lista?',
                    default => "Ya tengo {$photos} fotos. ¿Armo la lista?",
                }, ['rf:make:1' => 'Sí, ármala', ...($photos < self::MAX_PHOTOS ? ['rf:more:1' => 'Faltan fotos'] : [])]),
        };
    }

    private function choose(Business $business, Customer $customer, string $choice): void
    {
        [$what, $value] = array_pad(explode(':', $choice, 2), 2, '');
        match ($what) {
            'cause' => $this->answer($business, $customer, ['cause' => null], 'price'),
            'price' => $this->answer($business, $customer, ['price' => null], 'numbers'),
            'numbers' => $this->typedNumbers($business, $customer, $value),
            'more' => $this->whatsApp->sendText($business, $customer, 'Va, mándame las que faltan.'),
            'make' => $this->make($business, $customer),
            default => null,
        };
    }

    /**
     * Keep an answer and go to the next question not answered yet.
     *
     * @param  array<string, mixed>  $answer
     */
    private function answer(Business $business, Customer $customer, array $answer, string $next): bool
    {
        $this->remember($customer, $answer);
        $this->ask($business, $customer, $next);

        return true;
    }

    private function typedPrize(Business $business, Customer $customer, string $input): bool
    {
        $prize = self::phrase($input);
        if ($prize === null) {
            $this->ask($business, $customer, 'prize');

            return true;
        }

        return $this->answer($business, $customer, ['prize' => $prize], 'cause');
    }

    private function typedCause(Business $business, Customer $customer, string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();
        $none = preg_match('/^(no|nadie|ninguna?|sin causa|no es para ayudar.*|es normal)$/', $text) === 1;
        $name = preg_replace('/^(es\s+)?((vamos\s+a\s+|ayudemos\s+|para\s+)?(ayudar\s+)?(a|para)\s+)(?=\S)/iu', '', Str::squish($input));

        return $this->answer($business, $customer, ['cause' => $none ? null : self::phrase((string) $name, keepArticle: true)], 'price');
    }

    private function typedPrice(Business $business, Customer $customer, string $input): bool
    {
        if (preg_match('/\d[\d,]*(\.\d{1,2})?/', $input, $match) === 1 && ($price = (float) str_replace(',', '', $match[0])) > 0 && $price < 1_000_000) {
            return $this->answer($business, $customer, ['price' => $price], 'numbers');
        }

        $this->whatsApp->sendButtons($business, $customer, 'Escríbeme el precio del boleto con número, por ejemplo: 50. Si no quieres que salga en la lista, toca Sin precio.', ['rf:price:none' => 'Sin precio']);

        return true;
    }

    private function typedNumbers(Business $business, Customer $customer, string $input): bool
    {
        // "Del 1 al 100": the last one is how many.
        preg_match_all('/\d+/', str_replace(',', '', $input), $match);
        $numbers = $match[0] === [] ? 0 : (int) max(array_map(intval(...), $match[0]));
        if ($numbers >= RaffleList::MIN_NUMBERS && $numbers <= RaffleList::MAX_NUMBERS) {
            return $this->answer($business, $customer, ['numbers' => $numbers], 'photos');
        }

        $this->whatsApp->sendText($business, $customer, 'Escríbeme cuántos números van a ser, de '.RaffleList::MIN_NUMBERS.' a '.number_format(RaffleList::MAX_NUMBERS).'. Por ejemplo: 100.');

        return true;
    }

    private function typedAboutPhotos(Business $business, Customer $customer, string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->replaceMatches('/[^a-z ]/', '')->squish()->toString();
        $hasPhotos = ($this->state($customer)['photos'] ?? []) !== [];
        $ready = $hasPhotos ? '/^(si|sip|ya|listo|ok|va|sale|claro|son todas|es todo|seria todo|armala|hazla|asi)\b/' : '/^(no|ninguna|sin|asi)\b/';
        match (true) {
            preg_match($ready, $text) === 1 => $this->make($business, $customer),
            $hasPhotos && preg_match('/^(no|faltan?|espera|aun|todavia)\b/', $text) === 1 => $this->whatsApp->sendText($business, $customer, 'Va, mándame las que faltan.'),
            default => $this->ask($business, $customer, 'photos'),
        };

        return true;
    }

    private function make(Business $business, Customer $customer): void
    {
        $state = $this->state($customer);
        // An old button, or a question left without an answer.
        foreach (['prize', 'cause', 'price', 'numbers'] as $step) {
            if (! array_key_exists($step, $state) || ($state[$step] === null && in_array($step, ['prize', 'numbers'], true))) {
                $this->ask($business, $customer, $step);

                return;
            }
        }

        $raffle = new RaffleList($state['prize'], $state['cause'], $state['price'], $state['numbers']);
        $disk = Storage::disk(config('printing.disk'));
        $photos = array_values(array_filter(array_map(fn (string $path): ?string => $disk->get($path), $state['photos'] ?? [])));
        $pdf = $this->sheet->render($raffle, $photos, ShopLegend::for($business, QrSource::Raffle));

        try {
            $this->collector->addDocument($business, $customer, $pdf, 'Rifa '.trim((string) preg_replace('/[^\w ]+/', '', Str::ascii($raffle->prize))).'.pdf');
        } catch (MediaRejected $e) {
            $this->whatsApp->sendText($business, $customer, $e->getMessage());

            return;
        }
        $this->forget($customer);

        $sheets = count($raffle->sheets());
        $this->whatsApp->sendText($business, $customer, "Listo, te armé la lista de tu rifa «{$raffle->prize}» con {$raffle->numbers} números en ".($sheets === 1 ? '1 hoja' : "{$sheets} hojas").'. Enseguida te mando '.$business->previewPromise().'.');
    }

    /**
     * Other things the bot does, a greeting, or wanting a person: the raffle is left aside.
     */
    private static function wantsSomethingElse(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->replaceMatches('/[^a-z ]/', '')->squish()->toString();

        return in_array($input, [ProcessIncomingWhatsAppMessage::PRINT_BUTTON, ProcessIncomingWhatsAppMessage::HUMAN_BUTTON, ImageSearchConversation::BUTTON], true)
            || preg_match('/^(hola|buenas|buen dia|buenos dias|buenas tardes|buenas noches)\b/', $text) === 1
            || preg_match('/\b(hablar con|asesor|asesora)\b/', $text) === 1
            || PuzzleConversation::asksForPuzzle($input) !== null
            || TopicConversation::asksForTopic($input) !== null
            || ProcessIncomingWhatsAppMessage::wantsToPrint($input);
    }

    /**
     * The prize or the name as it goes on the sheet, or null when nothing is left.
     */
    private static function phrase(string $text, bool $keepArticle = false): ?string
    {
        // Emojis and quotes cannot be printed or are already around it.
        $text = Str::squish((string) preg_replace('/[^\p{L}\p{M}\p{N}\s.,$&+\/()\'%°ºª#:;¿?¡!-]/u', '', $text));
        if (! $keepArticle) {
            $text = (string) preg_replace('/^((se\s+)?rifa(mos|n|ré|remos)?\s+|es\s+)?(una?|unos|unas|el|la|los|las)\s+(?=\S)/iu', '', $text);
        }
        $text = trim($text, " \t.,;:-");

        return preg_match('/[\p{L}\p{N}]/u', $text) === 1 ? Str::ucfirst(rtrim(Str::limit($text, self::MAX_TEXT, ''))) : null;
    }

    /**
     * @return array{step?: string, prize?: string|null, cause?: string|null, price?: float|null, numbers?: int, photos?: list<string>, lastPhoto?: string, overOrder?: bool}
     */
    private function state(Customer $customer): array
    {
        return Cache::get("raffle:{$customer->id}", []);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function remember(Customer $customer, array $state): void
    {
        Cache::put("raffle:{$customer->id}", [...$this->state($customer), ...$state], now()->addHours(self::STATE_HOURS));
    }
}
