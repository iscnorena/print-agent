<?php

namespace App\Services\Bot;

use App\Enums\PageClass;
use App\Enums\QrSource;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerSearch;
use App\Services\Documents\ShopLegend;
use App\Services\Orders\OrderCollector;
use App\Services\Orders\OrderQuote;
use App\Services\Puzzles\Crossword;
use App\Services\Puzzles\PuzzleSheet;
use App\Services\Puzzles\PuzzleTopics;
use App\Services\Puzzles\WordSearch;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * "Sopa de letras de animales" or "crucigrama del cuerpo humano": the bot asks
 * the topic, easy or hard, and whether to add the answer sheet, then adds the
 * sheets to the order as PDFs, quoted and previewed like any other file.
 * Remembers where it is for a day (no table needed).
 */
class PuzzleConversation
{
    public const WORD_SEARCH = 'wordsearch';

    public const CROSSWORD = 'crossword';

    private const NAMES = [self::WORD_SEARCH => 'sopa de letras', self::CROSSWORD => 'crucigrama'];

    private const STATE_HOURS = 24;

    /** A second topic it does not know lets the message go to the rest of the bot. */
    private const MISSES = 2;

    public function __construct(
        private PuzzleTopics $topics,
        private WordSearch $wordSearch,
        private Crossword $crossword,
        private PuzzleSheet $sheet,
        private OrderCollector $collector,
        private WhatsAppClient $whatsApp,
    ) {}

    /**
     * What someone asking for a puzzle wants: its kind and the topic, if they said it.
     * Null when it is not that.
     *
     * @return array{kind: string, topic: string|null}|null
     */
    public static function asksForPuzzle(string $input): ?array
    {
        $pattern = '/\b(?<kind>sopas?\s+de\s+letras|crucigramas?)\b(\s+(de\s+la|de\s+los|de\s+las|del|de|sobre\s+(el|la|los|las)|sobre|acerca\s+de|con\s+el\s+tema\s+de|tema)\s+(?<topic>.+))?/iu';
        if (preg_match($pattern, Str::squish($input), $match) !== 1) {
            return null;
        }
        $topic = trim($match['topic'] ?? '', " \t.,;:!?");

        return [
            'kind' => str_starts_with(mb_strtolower($match['kind']), 'sopa') ? self::WORD_SEARCH : self::CROSSWORD,
            'topic' => $topic === '' ? null : $topic,
        ];
    }

    /**
     * Take the message when it belongs to a puzzle being made. False leaves it to the rest of the bot.
     */
    public function handle(Business $business, Customer $customer, string $input, bool $orderIsQuoting): bool
    {
        if (str_starts_with($input, 'pz:')) {
            $this->choose($business, $customer, substr($input, 3));

            return true;
        }

        $state = $this->state($customer);
        if (! $orderIsQuoting && ($asked = self::asksForPuzzle($input)) !== null && $business->offersTo($asked['kind'], $customer)) {
            $this->start($business, $customer, $asked['kind'], $asked['topic']);

            return true;
        }

        // While the bot asks about an order, its questions come first.
        $step = $orderIsQuoting ? null : ($state['step'] ?? null);
        if ($step === 'topic') {
            return $this->typedTopic($business, $customer, $input);
        }
        if ($step === 'level' && ($level = self::level($input)) !== null) {
            $this->chooseLevel($business, $customer, $level);

            return true;
        }
        if ($step === 'answers' && ($yes = self::yesNo($input)) !== null) {
            $this->make($business, $customer, $yes);

            return true;
        }

        return false;
    }

    public function start(Business $business, Customer $customer, string $kind, ?string $topic = null): void
    {
        $this->forget($customer);
        $this->remember($customer, ['kind' => $kind, 'step' => 'topic', 'misses' => 0]);

        if ($topic === null) {
            $this->askTopic($business, $customer, '¿De qué tema quieres tu '.self::NAMES[$kind].'? Elige uno o escríbelo, por ejemplo: animales.');

            return;
        }
        $this->typedTopic($business, $customer, $topic);
    }

    private function typedTopic(Business $business, Customer $customer, string $text): bool
    {
        $state = $this->state($customer);
        $key = $this->topics->find($text);
        if ($key !== null) {
            $this->chooseTopic($business, $customer, $key);

            return true;
        }

        // What they asked for and was missing: worth adding to the topics.
        CustomerSearch::record($business, $customer, $state['kind'] ?? self::WORD_SEARCH, $text);
        $misses = ($state['misses'] ?? 0) + 1;
        if ($misses >= self::MISSES) {
            $this->forget($customer);

            return false;
        }
        $this->remember($customer, ['misses' => $misses]);
        $this->askTopic($business, $customer, 'Todavía no tengo ese tema. Elige uno de estos o escribe otro.');

        return true;
    }

    private function askTopic(Business $business, Customer $customer, string $body): void
    {
        $rows = [];
        foreach (PuzzleTopics::POPULAR as $key) {
            $rows["pz:t:{$key}"] = $this->topics->get($key)['name'];
        }
        $rows['pz:all'] = 'Ver todos los temas';
        $this->whatsApp->sendList($business, $customer, $body, 'Elegir tema', $rows);
    }

    private function choose(Business $business, Customer $customer, string $choice): void
    {
        [$what, $value] = array_pad(explode(':', $choice, 2), 2, '');
        match ($what) {
            't' => $this->topics->get($value) !== null ? $this->chooseTopic($business, $customer, $value) : $this->askTopic($business, $customer, '¿De qué tema?'),
            'all' => $this->listAll($business, $customer),
            'l' => $this->chooseLevel($business, $customer, $value),
            'a' => $this->make($business, $customer, $value === '1'),
            default => null,
        };
    }

    private function listAll(Business $business, Customer $customer): void
    {
        $this->remember($customer, ['step' => 'topic', 'misses' => 0]);
        $names = array_column($this->topics->all(), 'name');
        $this->whatsApp->sendText($business, $customer, "Estos son los temas que tengo:\n\n".implode("\n", array_map(fn (string $name): string => "• {$name}", $names))."\n\nEscribe el que quieras.");
    }

    private function chooseTopic(Business $business, Customer $customer, string $key): void
    {
        $state = $this->state($customer);
        $kind = $state['kind'] ?? self::WORD_SEARCH;
        $this->remember($customer, ['topic' => $key, 'step' => 'level']);

        $name = $this->topics->get($key)['name'];
        CustomerSearch::record($business, $customer, $kind, $name);
        if ($kind === self::WORD_SEARCH) {
            $this->whatsApp->sendButtons($business, $customer, "Sopa de letras de «{$name}». ¿Fácil o difícil?\n\n"
                .'Fácil: '.WordSearch::EASY['words']." palabras, solo de izquierda a derecha y de arriba abajo.\n"
                .'Difícil: '.WordSearch::HARD['words'].' palabras, también en diagonal y al revés.', [
                    'pz:l:easy' => 'Fácil',
                    'pz:l:hard' => 'Difícil',
                ]);

            return;
        }

        $levels = Crossword::LEVELS;
        $this->whatsApp->sendButtons($business, $customer, "Crucigrama de «{$name}». ¿Qué nivel?\n\n"
            ."Preescolar: {$levels[Crossword::KIDS]['words']} palabras cortas, cuadros grandes y las palabras abajo para acomodarlas.\n"
            ."Fácil: {$levels[Crossword::EASY]['words']} palabras.\n"
            ."Difícil: {$levels[Crossword::HARD]['words']} palabras.", [
                'pz:l:'.Crossword::KIDS => 'Preescolar',
                'pz:l:'.Crossword::EASY => 'Fácil',
                'pz:l:'.Crossword::HARD => 'Difícil',
            ]);
    }

    private function chooseLevel(Business $business, Customer $customer, string $level): void
    {
        if (! isset($this->state($customer)['topic'])) {
            $this->askTopic($business, $customer, '¿De qué tema?');

            return;
        }
        $this->remember($customer, ['level' => isset(Crossword::LEVELS[$level]) ? $level : Crossword::EASY, 'step' => 'answers']);

        $price = $business->showsPrices() ? ' ('.OrderQuote::money($business->pagePrice(PageClass::Gray)).')' : '';
        $this->whatsApp->sendButtons($business, $customer, "¿También quieres la hoja de respuestas? Es una hoja más{$price}.", [
            'pz:a:1' => 'Sí, con respuestas',
            'pz:a:0' => 'No, solo la hoja',
        ]);
    }

    private function make(Business $business, Customer $customer, bool $answers): void
    {
        $state = $this->state($customer);
        $topic = isset($state['topic']) ? $this->topics->get($state['topic']) : null;
        if ($topic === null) {
            $this->askTopic($business, $customer, '¿De qué tema?');

            return;
        }
        $kind = $state['kind'] ?? self::WORD_SEARCH;
        $level = $state['level'] ?? Crossword::EASY;
        $this->forget($customer);
        $legend = ShopLegend::for($business, $kind === self::WORD_SEARCH ? QrSource::WordSearch : QrSource::Crossword);

        if ($kind === self::WORD_SEARCH) {
            // A word search has no level for preschool: the easy one.
            $puzzle = $this->wordSearch->make(array_keys($topic['words']), $level === Crossword::HARD);
            $sheets = [$this->sheet->wordSearch($puzzle, $topic['name'], $legend)];
            if ($answers) {
                $sheets[] = $this->sheet->wordSearch($puzzle, $topic['name'], $legend, answers: true);
            }
        } else {
            $puzzle = $this->crossword->make($topic['words'], $level);
            $sheets = [$this->sheet->crossword($puzzle, $topic['name'], $legend, wordBank: $level === Crossword::KIDS)];
            if ($answers) {
                $sheets[] = $this->sheet->crossword($puzzle, $topic['name'], $legend, answers: true);
            }
        }

        $name = ucfirst(self::NAMES[$kind])." {$topic['name']}";
        try {
            $this->collector->addDocument($business, $customer, $sheets[0], "{$name}.pdf");
            if (isset($sheets[1])) {
                $this->collector->addDocument($business, $customer, $sheets[1], "{$name} (respuestas).pdf");
            }
        } catch (MediaRejected $e) {
            $this->whatsApp->sendText($business, $customer, $e->getMessage());

            return;
        }

        $this->whatsApp->sendText($business, $customer, 'Listo, te armé '.($kind === self::WORD_SEARCH ? 'la sopa de letras' : 'el crucigrama')." de «{$topic['name']}»".($answers ? ' y su hoja de respuestas' : '').'. Enseguida te mando '.$business->previewPromise().'.');
    }

    /**
     * "preescolar", "fácil" or "difícil" written instead of tapped. Null when it is none.
     */
    private static function level(string $input): ?string
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return match (true) {
            preg_match('/\b(preescolar|kinder|kinda|super ?facil|muy facil|chiquit[oa]s?)\b/', $text) === 1 => Crossword::KIDS,
            preg_match('/\b(facil|sencill[oa]|easy)\b/', $text) === 1 => Crossword::EASY,
            preg_match('/\b(dificil|complicad[oa]|hard)\b/', $text) === 1 => Crossword::HARD,
            default => null,
        };
    }

    /**
     * "sí" or "no" written instead of tapped. Null when it is neither.
     */
    private static function yesNo(string $input): ?bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return match (true) {
            preg_match('/^(si|sip|sale|va|ok|claro|con respuestas?|tambien|si,? .*)$/', $text) === 1 => true,
            preg_match('/^(no|nop|nel|sin respuestas?|solo la hoja|no,? .*)$/', $text) === 1 => false,
            default => null,
        };
    }

    /**
     * @return array{kind?: string, step?: string, topic?: string, level?: string, misses?: int}
     */
    private function state(Customer $customer): array
    {
        return Cache::get("puzzle:{$customer->id}", []);
    }

    /**
     * @param  array{kind?: string, step?: string, topic?: string, level?: string, misses?: int}  $state
     */
    private function remember(Customer $customer, array $state): void
    {
        Cache::put("puzzle:{$customer->id}", [...$this->state($customer), ...$state], now()->addHours(self::STATE_HOURS));
    }

    public function forget(Customer $customer): void
    {
        Cache::forget("puzzle:{$customer->id}");
    }
}
