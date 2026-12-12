<?php

namespace App\Services\Images;

use App\Exceptions\MediaRejected;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Portraits from Wikimedia Commons (Hidalgo, Zapata, Sor Juana…), which Pixabay
 * does not have. Only public domain and CC0 files, so they print without credit.
 * Needs no key; searches are cached for 24 hours.
 */
class WikimediaClient
{
    public const API = 'https://commons.wikimedia.org/w/api.php';

    /** Files read per search: enough for several "Buscar más". */
    private const LIMIT = 40;

    /** Smaller than this prints poorly. */
    private const MIN_SIDE = 400;

    private const PRINT_WIDTH = 1280;

    /** Commons only serves standard widths (480 answers 400). */
    private const THUMB_WIDTH = 500;

    /** The copies Commons keeps ready. It stops serving clients that take the original files. */
    private const STANDARD_WIDTHS = [1280, 960, 500, 330, 250];

    /** Where Commons serves its files from. */
    private const FILE_HOSTS = ['upload.wikimedia.org', 'thumb.wikimedia.org'];

    private const CACHE_HOURS = 24;

    /** Copies of files with longer names are called something else. */
    private const LONGEST_NAME = 160;

    /** Files named after the person that are not about them: signatures, streets, schools, stations… */
    private const NOT_PORTRAIT = '/signature|firma|autograph|\bav(\.|enida)|\bcalle\b|\bcolonia\b|municipio|\bescuela|primaria|secundaria|estaci[oó]n|\bmetro\b|metrob[uú]s|mexib[uú]s|aeropuerto|hospital|\bplaza\b|mercado|placa|\bmarker\b|billete|banknote|\bmoneda|\bcoin\b|\bstamp\b|timbre|\bmap\b|mapa/iu';

    /** Licenses that need no credit on the printed sheet. */
    private const FREE = ['public domain', 'pd', 'cc0'];

    /**
     * Free files for a search, in Commons' order. Empty when Commons fails (the rest of the search goes on).
     *
     * @return list<array{id: int, type: string, thumb: string, image: string, width: int, height: int, tags: string, user: string, page: string}>
     */
    public function search(string $query): array
    {
        return Cache::remember('wikimedia:search2:'.md5(mb_strtolower($query)), now()->addHours(self::CACHE_HOURS), function () use ($query): array {
            try {
                $response = $this->http()->get(self::API, [
                    'action' => 'query',
                    'format' => 'json',
                    'generator' => 'search',
                    'gsrsearch' => Str::limit($query, 100, '').' filetype:bitmap',
                    'gsrnamespace' => 6,
                    'gsrlimit' => self::LIMIT,
                    'prop' => 'imageinfo',
                    'iiprop' => 'url|size|extmetadata',
                    'iiurlwidth' => self::PRINT_WIDTH,
                    'iiextmetadatafilter' => 'LicenseShortName|Artist',
                ])->throw();
            } catch (ConnectionException|RequestException $e) {
                logger()->warning('Wikimedia: search failed', ['error' => $e->getMessage()]);

                return [];
            }

            $pages = array_values($response->json('query.pages') ?? []);
            usort($pages, fn (array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

            $hits = [];
            foreach ($pages as $page) {
                $hit = self::hitFrom($page);
                if ($hit !== null) {
                    $hits[] = $hit;
                    Cache::put("wikimedia:hit:{$hit['id']}", $hit, now()->addHours(self::CACHE_HOURS));
                }
            }

            return $hits;
        });
    }

    /**
     * A result seen in the last 24 hours.
     *
     * @return array{id: int, type: string, thumb: string, image: string, width: int, height: int, tags: string, user: string, page: string}|null
     */
    public function hit(int $id): ?array
    {
        $hit = Cache::get("wikimedia:hit:{$id}");

        return is_array($hit) ? $hit : null;
    }

    /**
     * Download one of Commons' files (the image or its small copy).
     *
     * @throws MediaRejected
     */
    public function fetch(string $url): string
    {
        if (! in_array(parse_url($url, PHP_URL_HOST), self::FILE_HOSTS, true)) {
            throw new MediaRejected('Esa imagen ya no está disponible. Vuelve a buscarla.');
        }

        try {
            return $this->http()->timeout(30)->get($url)->throw()->body();
        } catch (ConnectionException|RequestException) {
            throw new MediaRejected('No se pudo descargar la imagen. Intenta otra vez.');
        }
    }

    /**
     * The address of a small original's largest standard copy. Any other address comes back as it is.
     */
    public static function standardCopy(string $url, int $originalWidth): string
    {
        $width = array_find(self::STANDARD_WIDTHS, fn (int $width): bool => $width < $originalWidth);
        if ($width === null || preg_match('~^https://upload\.wikimedia\.org/wikipedia/(?<wiki>[a-z]+)/(?<dir>\w/\w\w)/(?<name>[^/?]+\.(jpe?g|png))(\?|$)~i', $url, $match) !== 1
            || strlen(rawurldecode($match['name'])) > self::LONGEST_NAME) {
            return $url;
        }

        return "https://thumb.wikimedia.org/wikipedia/{$match['wiki']}/thumb/{$match['dir']}/{$match['name']}/{$width}px-{$match['name']}";
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array{id: int, type: string, thumb: string, image: string, width: int, height: int, tags: string, user: string, page: string}|null
     */
    private static function hitFrom(array $page): ?array
    {
        $info = $page['imageinfo'][0] ?? null;
        $title = (string) ($page['title'] ?? '');
        $license = Str::lower(strip_tags((string) ($info['extmetadata']['LicenseShortName']['value'] ?? '')));
        $free = array_filter(self::FREE, fn (string $kind): bool => str_starts_with($license, $kind)) !== [];
        if (! is_array($info) || ! $free || min((int) ($info['width'] ?? 0), (int) ($info['height'] ?? 0)) < self::MIN_SIDE
            || preg_match(self::NOT_PORTRAIT, $title) === 1) {
            return null;
        }

        // Files narrower than the print width come as the original.
        $image = self::standardCopy((string) ($info['thumburl'] ?? $info['url'] ?? ''), (int) $info['width']);

        return [
            'id' => (int) $page['pageid'],
            'type' => 'photo',
            // ".../1280px-x.jpg" or ".../lossy-page1-1280px-x.tiff.jpg" → the 500 px copy.
            'thumb' => (string) preg_replace_callback('~([/-])(\d+)px-~', fn (array $size): string => $size[1].min((int) $size[2], self::THUMB_WIDTH).'px-', $image, 1),
            'image' => $image,
            'width' => (int) $info['width'],
            'height' => (int) $info['height'],
            // "File:Miguel Hidalgo y Costilla.jpg" → "Miguel Hidalgo y Costilla".
            'tags' => Str::of($title)->after(':')->beforeLast('.')->replace('_', ' ')->limit(200, '')->toString(),
            'user' => Str::limit(trim(strip_tags((string) ($info['extmetadata']['Artist']['value'] ?? ''))), 255, ''),
            'page' => (string) ($info['descriptionurl'] ?? ''),
        ];
    }

    private function http(): PendingRequest
    {
        // Commons asks every client to say who it is.
        return Http::withUserAgent('PrintShopImageSearch/1.0')->timeout(15)
            // A burst of thumbnails sometimes gets "429 too many requests": wait and ask again.
            ->retry([1000, 3000], when: fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->status() === 429), throw: false);
    }
}
