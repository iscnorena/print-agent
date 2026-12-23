<?php

namespace App\Services\Images;

use App\Enums\Channel;
use App\Exceptions\MediaRejected;
use App\Models\BankImage;
use App\Models\BankImageUse;
use App\Models\Business;
use App\Models\ImageSearch;
use App\Services\Documents\ImageNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Image search for homework and the like, for the counter and the bot: images
 * already in the bank come first (the ones this shop used least lately first, so
 * classmates do not all take the same), then Pixabay. Whatever is chosen, or
 * shown by the bot, stays in the bank, and so does what each search showed.
 */
class ImageBank
{
    /** Shown per search, and per "Buscar más": a whole sheet at 6 per sheet. */
    public const RESULTS = 6;

    /** Uses counted for the rotation. */
    public const ROTATION_DAYS = 7;

    /** Pixabay pages read at most per search (20 each). */
    private const MAX_PAGES = 5;

    private const THUMB_PIXELS = 480;

    /** Pixabay pages read of the Mexican search before the one as written. */
    private const MEXICAN_PAGES = 2;

    /**
     * Mexican topics of school homework that Pixabay only gets right in English.
     * Each search word must start with one of the listed beginnings.
     */
    private const MEXICAN_TOPICS = [
        [['independencia'], 'mexico independence'],
        [['grito'], 'mexican independence day'],
        [['revolucion'], 'mexican revolution'],
        [['bandera'], 'mexican flag'],
        [['escudo'], 'mexico coat of arms'],
        [['himno'], 'mexican flag'],
        [['muerto'], 'day of the dead'],
        [['catrina'], 'catrina'],
        [['piramid'], 'mexico pyramid'],
        [['azteca'], 'aztec'],
        [['mapa', 'mexic'], 'mexican map'],
        [['republica', 'mexic'], 'mexican map'],
    ];

    /**
     * Mexican historical figures: their portraits come from Wikimedia Commons
     * (Pixabay has almost none). Each search word must start with one of the beginnings.
     */
    private const PORTRAITS = [
        [['hidalgo'], 'Miguel Hidalgo y Costilla'],
        [['morelos'], 'José María Morelos'],
        [['allende'], 'Ignacio Allende'],
        [['josefa'], 'Josefa Ortiz de Domínguez'],
        [['corregidora'], 'Josefa Ortiz de Domínguez'],
        [['leona'], 'Leona Vicario'],
        [['vicente', 'guerrero'], 'Vicente Guerrero'],
        [['iturbide'], 'Agustín de Iturbide'],
        [['guadalupe', 'victoria'], 'Guadalupe Victoria'],
        [['juarez'], 'Benito Juárez'],
        [['zaragoza'], 'Ignacio Zaragoza'],
        [['santa', 'anna'], 'Antonio López de Santa Anna'],
        [['maximiliano'], 'Maximiliano de Habsburgo'],
        [['porfirio'], 'Porfirio Díaz'],
        [['madero'], 'Francisco I. Madero'],
        [['zapata'], 'Emiliano Zapata'],
        [['pancho', 'villa'], 'Pancho Villa'],
        [['francisco', 'villa'], 'Pancho Villa'],
        [['carranza'], 'Venustiano Carranza'],
        [['obregon'], 'Álvaro Obregón'],
        [['lazaro', 'cardena'], 'Lázaro Cárdenas'],
        [['cuauhtemoc'], 'Cuauhtémoc'],
        [['moctezuma'], 'Moctezuma'],
        [['nezahualcoyotl'], 'Nezahualcóyotl'],
        [['sor', 'juana'], 'Sor Juana Inés de la Cruz'],
        [['nino', 'hero'], 'Niños Héroes'],
        [['frida'], 'Frida Kahlo'],
    ];

    /** Countries named in a search: then it is not about Mexico. */
    private const OTHER_COUNTRIES = ['usa', 'eeuu', 'estado', 'unido', 'americano', 'canada', 'francia', 'espana', 'inglaterra', 'japon', 'china', 'brasil', 'argentina', 'colombia', 'peru', 'chile', 'cuba', 'india', 'italia', 'alemania', 'rusia'];

    /** Tags of other countries' holidays and symbols, left out unless asked for ("día de la independencia" is not the 4th of July). */
    private const FOREIGN = ['usa', 'eeuu', 'unido', 'unidos', 'american', 'americano', 'americana', 'america', 'julio', 'july', 'sam', 'patriotic', 'patriotico', 'canada', 'thanksgiving', 'indonesia', 'ucrania', 'ukraine', 'turco', 'turkish'];

    /** Words that say nothing about the image. */
    private const FILLER = ['a', 'al', 'con', 'de', 'del', 'e', 'el', 'en', 'la', 'las', 'lo', 'los', 'o', 'para', 'por', 'que', 'sobre', 'u', 'un', 'una', 'unas', 'unos', 'y',
        'imagen', 'imagenes', 'dibujo', 'dibujos', 'foto', 'fotos', 'ilustracion', 'ilustraciones', 'busco', 'buscar', 'necesito', 'quiero', 'ocupo', 'me', 'mi', 'su', 'tu', 'porfa', 'favor',
        'imprimir', 'imprime', 'imprimen', 'impresion', 'tienes', 'tienen', 'puedes', 'pueden', 'manda', 'mandar', 'mandas', 'hola', 'buenas', 'buenos', 'dias', 'tardes', 'noches'];

    public function __construct(private PixabayClient $pixabay, private WikimediaClient $wikimedia) {}

    public function enabled(): bool
    {
        return $this->pixabay->enabled() || BankImage::query()->exists();
    }

    /**
     * The words of a search as the bank compares them: no accents, no filler,
     * plurals cut ("volcanes" → "volcan").
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', Str::of($text)->lower()->ascii()->toString(), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, fn (string $word): bool => ! in_array($word, self::FILLER, true) && strlen($word) > 1);

        return array_values(array_unique(array_map(fn (string $word): string => match (true) {
            strlen($word) > 4 && str_ends_with($word, 'es') => substr($word, 0, -2),
            strlen($word) > 3 && str_ends_with($word, 's') => substr($word, 0, -1),
            default => $word,
        }, $words)));
    }

    /**
     * What a search really asks for, e.g. "aparato digestivo" from "necesito una imagen del aparato digestivo".
     */
    public static function topic(string $text): string
    {
        $words = preg_split('/\s+/', trim(Str::of($text)->squish()->toString())) ?: [];
        $ascii = fn (string $word): string => Str::of($word)->lower()->ascii()->replaceMatches('/[^a-z0-9]/', '')->toString();
        while ($words !== [] && in_array($ascii($words[0]), self::FILLER, true)) {
            array_shift($words);
        }

        return Str::limit(implode(' ', $words), 100, '');
    }

    /**
     * The next results for a search, leaving out what was already shown. School
     * sheets come first: alone when the search is just what they are asked as, and
     * with the usual results after them when it says something else too.
     *
     * @param  list<string>  $exclude  keys already shown
     * @param  bool  $mostChosenFirst  for the bot, which shows one at a time: the one people choose for this
     *                                 search, even if it repeats. The counter shows several and rotates them.
     * @return list<ImageChoice>
     *
     * @throws PixabayUnavailable when the bank has nothing and Pixabay cannot be asked
     */
    public function search(Business $business, string $query, string $type = 'illustration', array $exclude = [], bool $mostChosenFirst = false): array
    {
        $words = self::words($query);
        if ($words === []) {
            return [];
        }

        $usual = fn (): array => $mostChosenFirst
            ? $this->mostChosen($business, $query, $words, $type, $exclude)
            : $this->usual($business, $query, $words, $type, $exclude);
        [$sheets, $exact] = $this->schoolSheets($business, $words, self::bankIds($exclude));
        if ($sheets === []) {
            return $usual();
        }
        if (! $exact) {
            $keys = array_column($sheets, 'key');
            try {
                $others = $usual();
            } catch (PixabayUnavailable) {
                $others = [];
            }
            $sheets = [...$sheets, ...array_filter($others, fn (ImageChoice $choice): bool => ! in_array($choice->key, $keys, true))];
        }

        return array_slice($sheets, 0, self::RESULTS);
    }

    /**
     * Whether a message is just the way a school sheet is asked for.
     */
    public function isSchoolSheet(string $text): bool
    {
        $words = self::words($text);

        return $words !== [] && BankImage::query()->whereNull('hidden_at')->whereNotNull('asked_as')->pluck('asked_as')
            ->contains(fn (string $askedAs): bool => self::asked($askedAs, $words) === count($words));
    }

    /**
     * The sheets uploaded by hand whose way of being asked is in the search, the closest first.
     * Photo or illustration does not matter: it is the one they were asked for.
     *
     * @param  list<string>  $words
     * @param  list<int>  $shown
     * @return array{list<ImageChoice>, bool} and whether the search says nothing else
     */
    private function schoolSheets(Business $business, array $words, array $shown): array
    {
        $found = BankImage::query()->whereNull('hidden_at')->whereNotNull('asked_as')->whereNotIn('id', $shown)->orderBy('id')->get()
            ->map(fn (BankImage $image): array => [self::asked((string) $image->asked_as, $words), $image])
            ->filter(fn (array $match): bool => $match[0] > 0)
            ->sortByDesc(fn (array $match): int => $match[0])->values();
        $exact = $found->filter(fn (array $match): bool => $match[0] === count($words));

        return [
            ($exact->isNotEmpty() ? $exact : $found)
                ->map(fn (array $match): ImageChoice => new ImageChoice("b{$match[1]->id}", $match[1]->tags, $this->recentUses($business, $match[1]), $match[1]))
                ->values()->all(),
            $exact->isNotEmpty(),
        ];
    }

    /**
     * How many words of the search the closest way of asking for a sheet covers, or 0 when none is whole in it.
     *
     * @param  list<string>  $words
     */
    private static function asked(string $askedAs, array $words): int
    {
        return max(0, ...array_map(function (string $line) use ($words): int {
            $asked = self::words($line);

            return $asked !== [] && array_diff($asked, $words) === [] ? count($asked) : 0;
        }, explode("\n", $askedAs)));
    }

    /**
     * The search without school sheets.
     *
     * @param  list<string>  $words
     * @param  list<string>  $exclude  keys already shown
     * @return list<ImageChoice>
     *
     * @throws PixabayUnavailable when the bank has nothing and Pixabay cannot be asked
     */
    private function usual(Business $business, string $query, array $words, string $type, array $exclude): array
    {
        if ($exclude === [] && ($saved = $this->savedSearch($business, $words, $type)) !== null) {
            return $saved;
        }

        $choices = [];
        $exclude = self::withBanked($exclude);

        $local = BankImage::query()
            ->whereNull('hidden_at')
            ->when($type !== 'all', fn ($builder) => $builder->where('kind', $type))
            ->where(function ($builder) use ($words): void {
                foreach ($words as $word) {
                    $builder->where('keywords', 'like', "% {$word}%");
                }
            })
            ->whereNotIn('id', self::bankIds($exclude))
            ->withCount(['uses as recent_uses' => fn ($builder) => $builder->where('business_id', $business->id)->where('created_at', '>=', now()->subDays(self::ROTATION_DAYS))])
            ->orderBy('recent_uses')
            ->orderByDesc('id')
            ->limit(self::RESULTS)
            ->get();
        foreach ($local as $image) {
            $choices[] = new ImageChoice("b{$image->id}", $image->tags, (int) $image->recent_uses, $image);
        }

        return $this->fillFromOutside($choices, $business, $query, $words, $type, $exclude);
    }

    /**
     * The search without school sheets, the most chosen for it first; then what it
     * showed other times and the rest of the bank. A list made in the admin is
     * shown whole before anything else.
     *
     * @param  list<string>  $words
     * @param  list<string>  $exclude  keys already shown
     * @return list<ImageChoice>
     *
     * @throws PixabayUnavailable when the bank has nothing and Pixabay cannot be asked
     */
    private function mostChosen(Business $business, string $query, array $words, string $type, array $exclude): array
    {
        $exclude = self::withBanked($exclude);
        $search = ImageSearch::query()->where('words', self::searchKey($words))->where('type', $type)->first();
        $saved = array_flip($search->bank_image_ids ?? []);
        $times = BankImageUse::query()->where('words', self::searchKey($words))->toBase()
            ->groupBy('bank_image_id')->selectRaw('bank_image_id, count(*) as times')->pluck('times', 'bank_image_id')->all();
        $matches = fn (BankImage $image): bool => array_filter($words, fn (string $word): bool => ! str_contains($image->keywords, " {$word}")) === [];

        $images = BankImage::query()
            ->whereNull('hidden_at')
            ->when($type !== 'all', fn ($builder) => $builder->where('kind', $type))
            ->whereNotIn('id', self::bankIds($exclude))
            ->where(fn ($builder) => $builder
                ->whereIn('id', [...array_keys($saved), ...array_keys($times)])
                ->orWhere(function ($builder) use ($words): void {
                    foreach ($words as $word) {
                        $builder->where('keywords', 'like', "% {$word}%");
                    }
                }))
            ->withCount('uses')
            ->get()
            // Uses from before searches were kept count when the image is about this.
            ->sortBy(fn (BankImage $image): array => [
                -(int) ($times[$image->id] ?? 0),
                $matches($image) ? -(int) $image->uses_count : 0,
                $saved[$image->id] ?? PHP_INT_MAX,
                -$image->id,
            ]);

        $chosenByHand = $search?->edited_at !== null ? $images->filter(fn (BankImage $image): bool => isset($saved[$image->id])) : collect();
        $choices = ($chosenByHand->isNotEmpty() ? $chosenByHand : $images)->take(self::RESULTS)
            ->map(fn (BankImage $image): ImageChoice => new ImageChoice("b{$image->id}", $image->tags, bank: $image))->values()->all();

        return $chosenByHand->isNotEmpty() ? $choices : $this->fillFromOutside($choices, $business, $query, $words, $type, $exclude);
    }

    /**
     * Complete the results with Wikimedia Commons and Pixabay.
     *
     * @param  list<ImageChoice>  $choices  what the bank had
     * @param  list<string>  $words
     * @param  list<string>  $exclude  keys already shown
     * @return list<ImageChoice>
     *
     * @throws PixabayUnavailable when the bank has nothing and Pixabay cannot be asked
     */
    private function fillFromOutside(array $choices, Business $business, string $query, array $words, string $type, array $exclude): array
    {
        $taken = array_flip([...$exclude, ...array_column($choices, 'key')]);

        // Portraits of historical figures: Wikimedia Commons, before Pixabay.
        if (count($choices) < self::RESULTS && ($portrait = self::portraitQuery($query, $words)) !== null) {
            $hits = $this->wikimedia->search($portrait);
            $banked = BankImage::query()->where('source', 'wikimedia')->whereIn('source_id', array_map(fn (array $hit): string => (string) $hit['id'], $hits))->get()->keyBy('source_id');
            foreach ($hits as $hit) {
                $image = $banked->get((string) $hit['id']);
                $key = $image !== null ? "b{$image->id}" : "w{$hit['id']}";
                if (isset($taken[$key]) || $image?->hidden_at !== null || count($choices) >= self::RESULTS) {
                    continue;
                }
                $choices[] = $image !== null ? new ImageChoice($key, $image->tags, $this->recentUses($business, $image), $image) : new ImageChoice($key, $hit['tags'], hit: $hit);
                $taken[$key] = true;
            }
        }

        // Customers are in Mexico: national topics are looked up first the way
        // Pixabay finds them (in English, "mexican flag"), then the search as written.
        $searches = [[implode(' ', self::topicWords($query)), 'es', self::MAX_PAGES]];
        if (($mexican = self::mexicanQuery($words)) !== null) {
            array_unshift($searches, [$mexican, 'en', self::MEXICAN_PAGES]);
        }

        foreach ($searches as [$pixabayQuery, $lang, $pages]) {
            for ($page = 1; count($choices) < self::RESULTS && $page <= $pages; $page++) {
                if (! $this->pixabay->enabled()) {
                    break 2;
                }
                try {
                    $pageHits = $this->pixabay->search($pixabayQuery, $type, $page, $lang);
                } catch (PixabayUnavailable $e) {
                    if ($choices === []) {
                        throw $e;
                    }
                    break 2;
                }
                $hits = array_values(array_filter($pageHits, fn (array $hit): bool => ! self::foreign($hit['tags'], $words)));

                $banked = BankImage::query()->where('source', 'pixabay')->whereIn('source_id', array_map(fn (array $hit): string => (string) $hit['id'], $hits))->get()->keyBy('source_id');
                foreach ($hits as $hit) {
                    $image = $banked->get((string) $hit['id']);
                    $key = $image !== null ? "b{$image->id}" : "p{$hit['id']}";
                    if (isset($taken[$key]) || $image?->hidden_at !== null || count($choices) >= self::RESULTS) {
                        continue;
                    }
                    $choices[] = $image !== null ? new ImageChoice($key, $image->tags, $this->recentUses($business, $image), $image) : new ImageChoice($key, $hit['tags'], hit: $hit);
                    $taken[$key] = true;
                }

                if (count($pageHits) < PixabayClient::PER_PAGE) {
                    break;
                }
            }
        }

        return $choices;
    }

    /**
     * A result of an earlier search by its key, or null when it is gone.
     */
    public function choice(string $key): ?ImageChoice
    {
        $id = (int) substr($key, 1);
        $source = ['p' => 'pixabay', 'w' => 'wikimedia'][$key[0] ?? ''] ?? null;
        $image = $source === null ? BankImage::find($id) : BankImage::query()->where('source', $source)->where('source_id', (string) $id)->first();
        if ($image !== null) {
            return $image->hidden_at === null ? new ImageChoice("b{$image->id}", $image->tags, bank: $image) : null;
        }
        $hit = match ($source) {
            'pixabay' => $this->pixabay->hit($id),
            'wikimedia' => $this->wikimedia->hit($id),
            default => null,
        };

        return $hit !== null ? new ImageChoice($key, $hit['tags'], hit: $hit) : null;
    }

    /**
     * The chosen image, kept in the bank (downloaded first when it is still on
     * Pixabay) and counted for this shop's rotation.
     *
     * @throws MediaRejected when it is not found or cannot be downloaded
     */
    public function take(Business $business, string $key, Channel $channel, ?string $query = null): BankImage
    {
        $image = match (true) {
            preg_match('/^b(\d+)$/', $key, $match) === 1 => BankImage::find((int) $match[1]),
            preg_match('/^p(\d+)$/', $key, $match) === 1 => $this->download('pixabay', (int) $match[1], $query),
            preg_match('/^w(\d+)$/', $key, $match) === 1 => $this->download('wikimedia', (int) $match[1], $query),
            default => null,
        } ?? throw new MediaRejected('Esa imagen ya no está disponible. Vuelve a buscarla.');

        // It answered this search too: next time these words find it here.
        $learned = self::keywords($image->keywords, (string) $query);
        if ($learned !== $image->keywords) {
            $image->update(['keywords' => $learned]);
        }

        $image->uses()->create([
            'business_id' => $business->id,
            'channel' => $channel,
            'words' => self::searchKey(self::words((string) $query)) ?: null,
            'query' => Str::limit(self::topic((string) $query), 150, '') ?: null,
        ]);

        return $image;
    }

    /**
     * Keep the images a search showed and which ones they were, adding them up
     * until there are enough to answer without asking Pixabay.
     *
     * The words of the search are not added to each image: some results have
     * little to do with it, and only the chosen ones proved they do.
     *
     * @param  list<string>  $keys
     */
    public function keepShown(string $query, string $type, array $keys): void
    {
        $ids = [];
        foreach ($keys as $key) {
            try {
                $ids[] = preg_match('/^b(\d+)$/', $key, $match) === 1
                    ? (int) $match[1]
                    : $this->download(str_starts_with($key, 'w') ? 'wikimedia' : 'pixabay', (int) substr($key, 1), null)->id;
            } catch (MediaRejected) {
                // That one will come from outside again.
            }
        }

        // School sheets go first by themselves.
        $ids = BankImage::query()->whereIn('id', $ids)->whereNotNull('asked_as')->pluck('id')->pipe(fn ($sheets): array => array_values(array_diff($ids, $sheets->all())));
        if ($ids === []) {
            return;
        }
        $search = ImageSearch::query()->firstOrNew(['words' => self::searchKey(self::words($query)), 'type' => $type]);
        // What was chosen in the admin stays.
        if ($search->edited_at === null) {
            $before = BankImage::query()->whereIn('id', $search->bank_image_ids ?? [])->whereNull('hidden_at')->pluck('id')->all();
            $ids = array_slice(array_values(array_unique([...array_values(array_intersect($search->bank_image_ids ?? [], $before)), ...$ids])), 0, self::RESULTS);
            $search->fill(['label' => Str::limit(self::topic($query), 150, ''), 'bank_image_ids' => $ids])->save();
        }
    }

    /**
     * What this search showed before, the least used by this shop first.
     *
     * @param  list<string>  $words
     * @return list<ImageChoice>|null
     */
    private function savedSearch(Business $business, array $words, string $type): ?array
    {
        $search = ImageSearch::query()->where('words', self::searchKey($words))->where('type', $type)->first();
        if ($search === null) {
            return null;
        }
        $images = BankImage::query()->whereIn('id', $search->bank_image_ids)->whereNull('hidden_at')->get()->keyBy('id');
        // A list chosen in the admin may be shorter; the others are searched again when one was hidden.
        if ($images->count() < ($search->edited_at !== null ? 1 : self::RESULTS)) {
            return null;
        }

        return collect($search->bank_image_ids)
            ->filter(fn (int $id): bool => isset($images[$id]))
            ->map(fn (int $id): ImageChoice => new ImageChoice("b{$id}", $images[$id]->tags, $this->recentUses($business, $images[$id]), $images[$id]))
            ->sortBy('recentUses')->values()->all();
    }

    /**
     * "ciclo agua" and "agua ciclo" are the same search.
     *
     * @param  list<string>  $words
     */
    public static function searchKey(array $words): string
    {
        sort($words);

        return Str::limit(implode(' ', $words), 150, '');
    }

    /**
     * The keys shown, plus the bank's key of those that were kept since.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function withBanked(array $keys): array
    {
        foreach (['p' => 'pixabay', 'w' => 'wikimedia'] as $letter => $source) {
            $ids = array_map(fn (string $key): string => substr($key, 1), array_filter($keys, fn (string $key): bool => str_starts_with($key, $letter)));
            if ($ids !== []) {
                $kept = BankImage::query()->where('source', $source)->whereIn('source_id', array_values($ids))->pluck('id');
                $keys = [...$keys, ...$kept->map(fn (int $id): string => "b{$id}")->all()];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Whether a Pixabay result belongs to another country when the customer did not ask for it.
     *
     * @param  list<string>  $asked  words of the search
     */
    public static function foreign(string $tags, array $asked): bool
    {
        $tagWords = self::words($tags);
        if (array_intersect($tagWords, ['mexico', 'mexican', 'mexicano', 'mexicana']) !== []) {
            return false; // "north america, mexico flag" is still Mexico.
        }

        return array_diff(array_intersect($tagWords, self::FOREIGN), $asked) !== [];
    }

    /**
     * What to ask Wikimedia Commons for, or null when the search is not a portrait:
     * a Mexican historical figure, or anything with "retrato".
     *
     * @param  list<string>  $words  words of the search
     */
    public static function portraitQuery(string $query, array $words): ?string
    {
        $has = fn (string $start): bool => array_filter($words, fn (string $word): bool => str_starts_with($word, $start)) !== [];
        foreach (self::PORTRAITS as [$starts, $name]) {
            if (array_filter($starts, fn (string $start): bool => ! $has($start)) === []) {
                return $name;
            }
        }
        if (in_array('retrato', $words, true)) {
            $person = trim((string) preg_replace('/^(de|del)\s+/iu', '', trim((string) preg_replace('/\bretratos?\b/iu', '', self::topic($query)))));

            return $person !== '' ? $person : null;
        }

        return null;
    }

    /**
     * How Pixabay finds a Mexican topic, or null when the search is not one.
     *
     * @param  list<string>  $words  words of the search
     */
    public static function mexicanQuery(array $words): ?string
    {
        $has = fn (string $start): bool => array_filter($words, fn (string $word): bool => str_starts_with($word, $start)) !== [];
        if (array_filter(self::OTHER_COUNTRIES, $has) !== []) {
            return null;
        }
        foreach (self::MEXICAN_TOPICS as [$starts, $query]) {
            if (array_filter($starts, fn (string $start): bool => ! $has($start)) === []) {
                return $query;
            }
        }

        return null;
    }

    /**
     * Times this shop used the image lately.
     */
    public function recentUses(Business $business, BankImage $image): int
    {
        return $image->uses()->where('business_id', $business->id)->where('created_at', '>=', now()->subDays(self::ROTATION_DAYS))->count();
    }

    /**
     * Searchable words, stored between spaces: " aparato digestivo cuerpo ".
     */
    public static function keywords(string ...$texts): string
    {
        $words = array_values(array_unique(array_merge(...array_map(self::words(...), $texts))));

        return ' '.implode(' ', $words).' ';
    }

    /**
     * @throws MediaRejected
     */
    private function download(string $source, int $id, ?string $query): BankImage
    {
        $existing = BankImage::query()->where('source', $source)->where('source_id', (string) $id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $hit = ($source === 'wikimedia' ? $this->wikimedia->hit($id) : $this->pixabay->hit($id))
            ?? throw new MediaRejected('Esa imagen ya no está en la búsqueda. Vuelve a buscarla.');

        $contents = $source === 'wikimedia' ? $this->wikimedia->fetch($hit['image']) : $this->pixabay->fetch($hit['image']);
        [$width, $height] = @getimagesizefromstring($contents) ?: throw MediaRejected::damaged();

        $disk = Storage::disk(config('printing.disk'));
        $name = "bank/{$source}-{$id}";
        $disk->put("{$name}.jpg", $contents);
        $disk->put("{$name}-thumb.jpg", self::thumbnail($contents));

        return DB::transaction(fn (): BankImage => BankImage::firstOrCreate(
            ['source' => $source, 'source_id' => (string) $id],
            [
                'kind' => $hit['type'] === 'photo' ? 'photo' : 'illustration',
                'path' => "{$name}.jpg",
                'thumb_path' => "{$name}-thumb.jpg",
                'width' => $width,
                'height' => $height,
                'tags' => Str::limit($hit['tags'], 1000, ''),
                'keywords' => self::keywords($hit['tags'], (string) $query),
                'author' => Str::limit($hit['user'], 255, ''),
                'page_url' => Str::limit($hit['page'], 255, ''),
            ],
        ));
    }

    /**
     * The small copy to show, whole.
     */
    public static function thumbnail(string $contents): string
    {
        ImageNormalizer::allowMemory();
        $image = @imagecreatefromstring($contents) ?: throw MediaRejected::damaged();
        $scale = min(1, self::THUMB_PIXELS / max(imagesx($image), imagesy($image)));
        $thumb = imagescale($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale))) ?: $image;
        ob_start();
        imagejpeg($thumb, null, 82);

        return (string) ob_get_clean();
    }

    /**
     * @param  list<string>  $keys
     * @return list<int>
     */
    private static function bankIds(array $keys): array
    {
        return array_values(array_map(fn (string $key): int => (int) substr($key, 1), array_filter($keys, fn (string $key): bool => preg_match('/^b\d+$/', $key) === 1)));
    }

    /**
     * Words sent to Pixabay: the topic without filler, accents kept.
     *
     * @return list<string>
     */
    private static function topicWords(string $query): array
    {
        return preg_split('/\s+/', self::topic($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
