<?php

namespace App\Services\Topics;

use App\Services\Images\WikimediaClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Finds the Spanish Wikipedia article for a school topic ("Benito Juárez",
 * "sistema solar") and reads its text and main image. Needs no key; articles
 * are cached for a day.
 */
class WikipediaClient
{
    public const API = 'https://es.wikipedia.org/w/api.php';

    private const CACHE_HOURS = 24;

    /** Enough text to fill a sheet several times over. */
    private const MAX_BLOCKS = 80;

    /** Sections that are lists of sources and links, not text to read. */
    private const SKIP = '/^(referencias|notas|notas y referencias|v[eé]ase tambi[eé]n|enlaces externos|bibliograf[ií]a|fuentes|galer[ií]a|lecturas adicionales|obras|filmograf[ií]a|discograf[ií]a)$/iu';

    /**
     * Null when Wikipedia has no article for it.
     *
     * @throws WikipediaUnavailable
     */
    public function article(string $query): ?TopicArticle
    {
        $query = Str::of($query)->squish()->limit(100, '')->toString();
        if ($query === '') {
            return null;
        }

        $cached = Cache::get($key = 'wikipedia:article2:'.md5(mb_strtolower($query)));
        if ($cached instanceof TopicArticle) {
            return $cached;
        }

        try {
            $article = $this->find($query);
        } catch (ConnectionException|RequestException $e) {
            logger()->warning('Wikipedia: request failed', ['error' => $e->getMessage()]);

            throw new WikipediaUnavailable('Wikipedia did not answer.', previous: $e);
        }
        if ($article !== null) {
            Cache::put($key, $article, now()->addHours(self::CACHE_HOURS));
        }

        return $article;
    }

    /**
     * Ask again next time instead of using the copy of the last 24 hours.
     */
    public function forget(string $query): void
    {
        Cache::forget('wikipedia:article2:'.md5(mb_strtolower(Str::of($query)->squish()->limit(100, '')->toString())));
    }

    /**
     * Headings and paragraphs of an article's plain text, without the source lists.
     *
     * @return list<array{0: 'p'|'h2'|'h3', 1: string}>
     */
    public static function blocks(string $extract): array
    {
        $blocks = [];
        $skipping = 0;
        foreach (preg_split('/\R/u', $extract) ?: [] as $line) {
            $line = self::clean($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(={2,})\s*(.+?)\s*=+$/u', $line, $heading) === 1) {
                $level = strlen($heading[1]);
                if ($skipping > 0 && $level > $skipping) {
                    continue;
                }
                $skipping = preg_match(self::SKIP, $heading[2]) === 1 ? $level : 0;
                if ($skipping === 0) {
                    $blocks[] = [$level === 2 ? 'h2' : 'h3', $heading[2]];
                }

                continue;
            }
            if ($skipping > 0 || mb_strlen($line) < 40) {
                // Lone short lines are captions or list leftovers.
                continue;
            }
            $blocks[] = ['p', $line];
            if (count($blocks) >= self::MAX_BLOCKS) {
                break;
            }
        }

        // A heading with nothing under it says nothing.
        return array_values(array_filter($blocks, fn (array $block, int $i): bool => $block[0] === 'p' || ($blocks[$i + 1][0] ?? null) === 'p', ARRAY_FILTER_USE_BOTH));
    }

    private static function clean(string $text): string
    {
        return Str::of($text)
            ->replace(["\u{200B}", "\u{00A0}"], ['', ' '])
            ->replaceMatches('/\s+([,.;:)])/u', '$1')
            ->replaceMatches('/\(\s*\)/u', '')
            ->squish()
            ->toString();
    }

    /**
     * @throws ConnectionException|RequestException|WikipediaUnavailable
     */
    private function find(string $query): ?TopicArticle
    {
        // The best match that is an article, not a list of meanings.
        $pages = $this->ask([
            'generator' => 'search', 'gsrsearch' => $query, 'gsrlimit' => 5, 'gsrnamespace' => 0,
            'prop' => 'pageprops', 'ppprop' => 'disambiguation',
        ]);
        usort($pages, fn (array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
        $title = collect($pages)->first(fn (array $page): bool => ! isset($page['pageprops']['disambiguation']))['title'] ?? null;
        if (! is_string($title)) {
            return null;
        }

        $page = $this->ask([
            'redirects' => 1,
            'titles' => $title,
            'prop' => 'extracts|pageimages|info', 'inprop' => 'url',
            'explaintext' => 1, 'exsectionformat' => 'wiki',
            'piprop' => 'thumbnail|name|original', 'pithumbsize' => 1000,
        ], needs: 'extract')[0] ?? [];

        $blocks = self::blocks((string) ($page['extract'] ?? ''));
        if (($blocks[0][0] ?? null) !== 'p') {
            return null;
        }

        $image = $page['thumbnail']['source'] ?? null;
        $file = $page['pageimage'] ?? null;

        return new TopicArticle(
            title: (string) ($page['title'] ?? $title),
            url: (string) ($page['fullurl'] ?? 'https://es.wikipedia.org/wiki/'.rawurlencode(str_replace(' ', '_', $title))),
            blocks: $blocks,
            imageUrl: is_string($image) ? WikimediaClient::standardCopy($image, (int) ($page['original']['width'] ?? 0)) : null,
            imageCredit: is_string($image) && is_string($file) ? $this->credit($file) : null,
        );
    }

    /**
     * The pages of a query. Wikipedia also says it is busy inside a normal
     * answer (an "error", or a page without the text asked for): ask again,
     * so it is never taken as "there is no such topic".
     *
     * @param  array<string, mixed>  $query
     * @param  string|null  $needs  what every page must bring
     * @return list<array<string, mixed>>
     *
     * @throws ConnectionException|RequestException|WikipediaUnavailable
     */
    private function ask(array $query, ?string $needs = null): array
    {
        foreach ([1, 3, 0] as $wait) {
            $answer = $this->http()->get(self::API, ['action' => 'query', 'format' => 'json', 'formatversion' => 2, ...$query])->throw()->json();
            $pages = $answer['query']['pages'] ?? [];
            $incomplete = $needs !== null && collect($pages)->contains(fn (array $page): bool => ! isset($page[$needs]) && ! isset($page['missing']));
            if (is_array($answer) && ! isset($answer['error']) && ! $incomplete) {
                return $pages;
            }
            Sleep::for($wait)->seconds();
        }

        logger()->warning('Wikipedia: incomplete answer', ['error' => $answer['error']['code'] ?? null]);

        throw new WikipediaUnavailable('Wikipedia did not answer in full.');
    }

    /**
     * "Pelegrín Clavé, dominio público": who made the image and its license.
     */
    private function credit(string $file): ?string
    {
        try {
            $meta = $this->http()->get(self::API, [
                'action' => 'query', 'format' => 'json', 'formatversion' => 2,
                'titles' => 'Archivo:'.$file,
                'prop' => 'imageinfo', 'iiprop' => 'extmetadata', 'iiextmetadatafilter' => 'Artist|LicenseShortName',
            ])->throw()->json('query.pages.0.imageinfo.0.extmetadata') ?? [];
        } catch (ConnectionException|RequestException) {
            return null;
        }

        $artist = Str::of(html_entity_decode(strip_tags((string) ($meta['Artist']['value'] ?? '')), ENT_QUOTES | ENT_HTML5))->squish()->limit(80)->toString();
        $license = trim(strip_tags((string) ($meta['LicenseShortName']['value'] ?? '')));
        if (preg_match('/^(public domain|pd\b|dominio p)/i', $license) === 1) {
            $license = 'dominio público';
        }
        $credit = implode(', ', array_filter([$artist, $license], fn (string $part): bool => $part !== ''));

        return $credit === '' ? null : $credit;
    }

    private function http(): PendingRequest
    {
        // Wikipedia asks every client to say who it is.
        return Http::withUserAgent('PrintShopImageSearch/1.0')->timeout(15)
            // Several customers at once can get "429 too many requests": wait and ask again.
            ->retry([1000, 3000, 6000], when: fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())), throw: false);
    }
}
