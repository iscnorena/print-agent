<?php

namespace App\Services\Images;

use App\Exceptions\MediaRejected;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Free images from Pixabay, always with SafeSearch and in Spanish. Each call
 * brings a page of 20 so "Buscar más" rarely asks again; pages are cached for
 * 24 hours, as Pixabay asks, and images are downloaded before use.
 */
class PixabayClient
{
    public const API = 'https://pixabay.com/api/';

    public const PER_PAGE = 20;

    /** What is chosen → Pixabay's image_type. */
    public const TYPES = ['illustration' => 'illustration', 'photo' => 'photo', 'all' => 'all'];

    /** Narrower than this prints poorly even on half a sheet. */
    private const MIN_WIDTH = 800;

    private const CACHE_HOURS = 24;

    public function enabled(): bool
    {
        return filled(config('services.pixabay.key'));
    }

    /**
     * One page of results; an empty list when there are no more.
     *
     * @return list<array{id: int, type: string, thumb: string, image: string, width: int, height: int, tags: string, user: string, page: string}>
     *
     * @throws PixabayUnavailable
     */
    public function search(string $query, string $type = 'illustration', int $page = 1, string $lang = 'es'): array
    {
        $imageType = self::TYPES[$type] ?? 'all';
        $cacheKey = 'pixabay:search:'.md5(mb_strtolower($query)."|{$imageType}|{$page}".($lang === 'es' ? '' : "|{$lang}"));

        return Cache::remember($cacheKey, now()->addHours(self::CACHE_HOURS), function () use ($query, $imageType, $page, $lang): array {
            if (! $this->enabled()) {
                throw new PixabayUnavailable('La búsqueda de imágenes no está configurada.');
            }

            try {
                // A dropped connection gets two more tries before the customer hears of it.
                $response = Http::timeout(15)->retry(3, 500, fn (Throwable $e): bool => $e instanceof ConnectionException, throw: false)->get(self::API, [
                    'key' => config('services.pixabay.key'),
                    'q' => Str::limit($query, 100, ''),
                    'lang' => $lang,
                    'image_type' => $imageType,
                    'safesearch' => 'true',
                    'min_width' => self::MIN_WIDTH,
                    'per_page' => self::PER_PAGE,
                    'page' => $page,
                ]);
                // Past the last page Pixabay answers 400: there are simply no more.
                if ($response->status() === 400 && $page > 1) {
                    return [];
                }
                $response->throw();
            } catch (ConnectionException|RequestException $e) {
                logger()->warning('Pixabay: search failed', [
                    'status' => $e instanceof RequestException ? $e->response->status() : null,
                    'error' => str_replace((string) config('services.pixabay.key'), '***', $e->getMessage()),
                ]);

                throw new PixabayUnavailable('No se pudo buscar en este momento. Intenta otra vez en un rato.');
            }

            $hits = array_map(fn (array $hit): array => [
                'id' => (int) $hit['id'],
                'type' => (string) ($hit['type'] ?? ''),
                'thumb' => (string) $hit['webformatURL'],
                'image' => (string) $hit['largeImageURL'],
                'width' => (int) $hit['imageWidth'],
                'height' => (int) $hit['imageHeight'],
                'tags' => (string) ($hit['tags'] ?? ''),
                'user' => (string) ($hit['user'] ?? ''),
                'page' => (string) ($hit['pageURL'] ?? ''),
            ], $response->json('hits') ?? []);

            foreach ($hits as $hit) {
                Cache::put("pixabay:hit:{$hit['id']}", $hit, now()->addHours(self::CACHE_HOURS));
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
        $hit = Cache::get("pixabay:hit:{$id}");

        return is_array($hit) ? $hit : null;
    }

    /**
     * Download one of Pixabay's files (the image or its small copy).
     *
     * @throws MediaRejected
     */
    public function fetch(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host !== 'pixabay.com' && ! str_ends_with($host, '.pixabay.com')) {
            throw new MediaRejected('Esa imagen ya no está disponible. Vuelve a buscarla.');
        }

        try {
            return Http::timeout(30)->retry(3, 500, fn (Throwable $e): bool => $e instanceof ConnectionException, throw: false)->get($url)->throw()->body();
        } catch (ConnectionException|RequestException) {
            throw new MediaRejected('No se pudo descargar la imagen. Intenta otra vez.');
        }
    }
}
