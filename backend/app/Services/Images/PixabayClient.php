<?php

namespace App\Services\Images;

use App\Exceptions\MediaRejected;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Free images from Pixabay for the counter, for homework and the like: a few
 * results per search, always with SafeSearch. Searches are cached for 24 hours
 * (as Pixabay asks) and the chosen images are downloaded here before printing.
 */
class PixabayClient
{
    public const API = 'https://pixabay.com/api/';

    /** Few results: the counter picks fast, and the search can be refined. */
    public const RESULTS = 5;

    /** What the counter chooses → Pixabay's image_type. */
    public const TYPES = ['ilustracion' => 'illustration', 'foto' => 'photo', 'todas' => 'all'];

    /** Narrower than this prints poorly even on half a sheet. */
    private const MIN_WIDTH = 800;

    private const CACHE_HOURS = 24;

    public function enabled(): bool
    {
        return filled(config('services.pixabay.key'));
    }

    /**
     * @return list<array{id: int, thumb: string, width: int, height: int, tags: string, user: string, page: string}>
     *
     * @throws PixabayUnavailable
     */
    public function search(string $query, string $type = 'ilustracion'): array
    {
        $query = Str::of($query)->squish()->limit(100, '')->toString();
        $imageType = self::TYPES[$type] ?? self::TYPES['ilustracion'];
        if ($query === '') {
            return [];
        }

        $hits = Cache::remember('pixabay:search:'.md5(mb_strtolower($query).'|'.$imageType), now()->addHours(self::CACHE_HOURS), function () use ($query, $imageType): array {
            if (! $this->enabled()) {
                throw new PixabayUnavailable('La búsqueda de imágenes no está configurada.');
            }

            try {
                $response = Http::timeout(15)->get(self::API, [
                    'key' => config('services.pixabay.key'),
                    'q' => $query,
                    'lang' => 'es',
                    'image_type' => $imageType,
                    'safesearch' => 'true',
                    'min_width' => self::MIN_WIDTH,
                    'per_page' => self::RESULTS,
                ])->throw();
            } catch (ConnectionException|RequestException $e) {
                logger()->warning('Pixabay: search failed', ['status' => $e instanceof RequestException ? $e->response->status() : null]);

                throw new PixabayUnavailable('Pixabay no respondió. Intenta otra vez en un momento.');
            }

            $hits = array_map(fn (array $hit): array => [
                'id' => (int) $hit['id'],
                'thumb' => (string) $hit['webformatURL'],
                'image' => (string) $hit['largeImageURL'],
                'width' => (int) $hit['imageWidth'],
                'height' => (int) $hit['imageHeight'],
                'tags' => (string) ($hit['tags'] ?? ''),
                'user' => (string) ($hit['user'] ?? ''),
                'page' => (string) ($hit['pageURL'] ?? ''),
                'query' => $query,
            ], array_slice($response->json('hits') ?? [], 0, self::RESULTS));

            // Remembered by id so the counter can print what it saw.
            foreach ($hits as $hit) {
                Cache::put("pixabay:hit:{$hit['id']}", $hit, now()->addHours(self::CACHE_HOURS));
            }

            return $hits;
        });

        return array_map(fn (array $hit): array => array_diff_key($hit, ['image' => true, 'query' => true]), $hits);
    }

    /**
     * Download an image found in the last 24 hours to a local file, named after
     * what was searched ("aparato digestivo.jpg"). The caller deletes it.
     *
     * @return array{path: string, name: string}
     *
     * @throws MediaRejected when it was not found here or cannot be downloaded
     */
    public function download(int $id): array
    {
        $hit = Cache::get("pixabay:hit:{$id}");
        $host = is_array($hit) ? (string) parse_url($hit['image'], PHP_URL_HOST) : '';
        if ($host !== 'pixabay.com' && ! str_ends_with($host, '.pixabay.com')) {
            throw new MediaRejected('Esa imagen ya no está en la búsqueda. Vuelve a buscarla.');
        }

        try {
            $body = Http::timeout(30)->get($hit['image'])->throw()->body();
        } catch (ConnectionException|RequestException) {
            throw new MediaRejected('No se pudo descargar la imagen de Pixabay. Intenta otra vez.');
        }

        $dir = storage_path('app/tmp');
        File::ensureDirectoryExists($dir);
        $path = $dir.'/pixabay-'.Str::uuid().'.jpg';
        File::put($path, $body);

        return ['path' => $path, 'name' => Str::of($hit['query'])->limit(60, '')->trim()->append('.jpg')->toString()];
    }
}
