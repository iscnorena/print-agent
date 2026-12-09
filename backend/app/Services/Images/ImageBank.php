<?php

namespace App\Services\Images;

use App\Enums\Channel;
use App\Exceptions\MediaRejected;
use App\Models\BankImage;
use App\Models\Business;
use App\Services\Documents\ImageNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Image search for homework and the like, for the counter and the bot: images
 * already in the bank come first (the ones this shop used least lately first, so
 * classmates do not all take the same), then Pixabay. Whatever gets printed or
 * chosen stays in the bank, with the words it was found with.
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

    /** Words that say nothing about the image. */
    private const FILLER = ['a', 'al', 'con', 'de', 'del', 'e', 'el', 'en', 'la', 'las', 'lo', 'los', 'o', 'para', 'por', 'que', 'sobre', 'u', 'un', 'una', 'unas', 'unos', 'y',
        'imagen', 'imagenes', 'dibujo', 'dibujos', 'foto', 'fotos', 'ilustracion', 'ilustraciones', 'busco', 'buscar', 'necesito', 'quiero', 'ocupo', 'me', 'mi', 'su', 'tu', 'porfa', 'favor',
        'imprimir', 'imprime', 'imprimen', 'impresion', 'tienes', 'tienen', 'puedes', 'pueden', 'manda', 'mandar', 'mandas', 'hola', 'buenas', 'buenos', 'dias', 'tardes', 'noches'];

    public function __construct(private PixabayClient $pixabay) {}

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
     * The next results for a search, leaving out what was already shown.
     *
     * @param  list<string>  $exclude  keys already shown
     * @return list<ImageChoice>
     *
     * @throws PixabayUnavailable when the bank has nothing and Pixabay cannot be asked
     */
    public function search(Business $business, string $query, string $type = 'illustration', array $exclude = []): array
    {
        $words = self::words($query);
        if ($words === []) {
            return [];
        }

        $choices = [];
        $taken = array_flip($exclude);

        $local = BankImage::query()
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
            $taken["b{$image->id}"] = true;
        }

        for ($page = 1; count($choices) < self::RESULTS && $page <= self::MAX_PAGES; $page++) {
            if (! $this->pixabay->enabled()) {
                break;
            }
            try {
                $hits = $this->pixabay->search(implode(' ', self::topicWords($query)), $type, $page);
            } catch (PixabayUnavailable $e) {
                if ($choices === []) {
                    throw $e;
                }
                break;
            }

            $banked = BankImage::query()->where('source', 'pixabay')->whereIn('source_id', array_map(fn (array $hit): string => (string) $hit['id'], $hits))->get()->keyBy('source_id');
            foreach ($hits as $hit) {
                $image = $banked->get((string) $hit['id']);
                $key = $image !== null ? "b{$image->id}" : "p{$hit['id']}";
                if (isset($taken[$key]) || count($choices) >= self::RESULTS) {
                    continue;
                }
                $choices[] = $image !== null ? new ImageChoice($key, $image->tags, $this->recentUses($business, $image), $image) : new ImageChoice($key, $hit['tags'], hit: $hit);
                $taken[$key] = true;
            }

            if (count($hits) < PixabayClient::PER_PAGE) {
                break;
            }
        }

        return $choices;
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
            preg_match('/^p(\d+)$/', $key, $match) === 1 => $this->fromPixabay((int) $match[1], $query),
            default => null,
        } ?? throw new MediaRejected('Esa imagen ya no está disponible. Vuelve a buscarla.');

        // It answered this search too: next time these words find it here.
        $learned = self::keywords($image->keywords, (string) $query);
        if ($learned !== $image->keywords) {
            $image->update(['keywords' => $learned]);
        }

        $image->uses()->create(['business_id' => $business->id, 'channel' => $channel]);

        return $image;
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

    private function fromPixabay(int $id, ?string $query): ?BankImage
    {
        $existing = BankImage::query()->where('source', 'pixabay')->where('source_id', (string) $id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $hit = $this->pixabay->hit($id) ?? throw new MediaRejected('Esa imagen ya no está en la búsqueda. Vuelve a buscarla.');
        $contents = $this->pixabay->fetch($hit['image']);
        [$width, $height] = @getimagesizefromstring($contents) ?: throw MediaRejected::damaged();

        $disk = Storage::disk(config('printing.disk'));
        $name = 'bank/pixabay-'.$id;
        $disk->put("{$name}.jpg", $contents);
        $disk->put("{$name}-thumb.jpg", self::thumbnail($contents));

        return DB::transaction(fn (): BankImage => BankImage::firstOrCreate(
            ['source' => 'pixabay', 'source_id' => (string) $id],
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

    private static function thumbnail(string $contents): string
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
