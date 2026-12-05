<?php

namespace App\Services\Documents;

use App\Exceptions\MediaRejected;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessFailed;

/**
 * Reads PDFs with poppler-utils: page count, how much of each page is in
 * color, and page images for previews.
 */
class PdfTools
{
    /** A pixel lighter than this in every channel is bare paper. */
    private const PAPER_WHITE = 235;

    /**
     * @throws MediaRejected when the PDF is damaged or asks for a password
     */
    public function pageCount(string $pdfPath): int
    {
        $result = Process::timeout(30)->run([config('documents.pdfinfo'), $pdfPath]);

        if ($result->failed()) {
            throw str_contains(strtolower($result->errorOutput()), 'password')
                ? MediaRejected::passwordProtected()
                : MediaRejected::damaged();
        }

        if (preg_match('/^Pages:\s+(\d+)/m', $result->output(), $match) !== 1 || (int) $match[1] < 1) {
            throw MediaRejected::damaged();
        }

        return (int) $match[1];
    }

    /**
     * Width and height of each page as seen, in points.
     *
     * @return list<array{float, float}>
     */
    public function pageSizes(string $pdfPath, int $pages): array
    {
        $result = Process::timeout(30)->run([config('documents.pdfinfo'), '-f', '1', '-l', (string) $pages, $pdfPath]);
        preg_match_all('/^Page\s+\d+ size:\s+([\d.]+) x ([\d.]+) pts/m', $result->output(), $matches, PREG_SET_ORDER);

        return array_map(fn (array $match): array => [(float) $match[1], (float) $match[2]], $matches);
    }

    /**
     * The same document with every page whole and centered on a letter sheet
     * (portrait or landscape, as each page is), still text and vectors. Null when it could not be done.
     */
    public function toLetter(string $pdfPath): ?string
    {
        return $this->withTempDir(function (string $dir) use ($pdfPath): ?string {
            $target = "{$dir}/carta.pdf";

            try {
                $result = Process::timeout((int) config('documents.letter_timeout'))
                    ->run([config('documents.pdftocairo'), '-pdf', '-paper', 'letter', '-expand', $pdfPath, $target]);
                $error = $result->successful() ? null : $result->errorOutput();
            } catch (ProcessTimedOutException|ProcessFailed $e) {
                $error = $e->getMessage();
            }

            if ($error !== null || ! is_file($target) || filesize($target) === 0) {
                logger()->warning('PDF could not be fitted to letter', ['error' => Str::limit((string) $error, 300)]);

                return null;
            }

            return (string) file_get_contents($target);
        });
    }

    /**
     * Share of each page (0 to 1) that is in color, measured on a small render.
     *
     * @return list<float>
     */
    public function colorAreas(string $pdfPath): array
    {
        return $this->withTempDir(function (string $dir) use ($pdfPath): array {
            $this->run([config('documents.pdftoppm'), '-r', '20', $pdfPath, "{$dir}/p"]);

            $pages = glob("{$dir}/p-*.ppm") ?: [];
            natsort($pages);

            return array_values(array_map(fn (string $file): float => self::colorShare((string) file_get_contents($file)), $pages));
        });
    }

    /**
     * One page as a JPEG, for previews.
     */
    public function renderPage(string $pdfPath, int $page, int $dpi, bool $grayscale = false): string
    {
        return $this->withTempDir(function (string $dir) use ($pdfPath, $page, $dpi, $grayscale): string {
            $this->run(array_values(array_filter([
                config('documents.pdftoppm'), '-f', (string) $page, '-l', (string) $page, '-r', (string) $dpi,
                '-jpeg', '-jpegopt', 'quality=80', $grayscale ? '-gray' : null, '-singlefile', $pdfPath, "{$dir}/page",
            ])));

            return (string) file_get_contents("{$dir}/page.jpg");
        });
    }

    /**
     * How much of a page is in color, for pricing. Below documents.min_color_area of
     * vivid color it is a black and white page, and the share of vivid pixels says so.
     * A page with color counts every inked pixel, as a photo's whites, grays and
     * shadows also take ink: a sheet of photos is charged as full.
     *
     * The image is a binary PPM (P6).
     */
    public static function colorShare(string $ppm): float
    {
        if (preg_match('/^P6\s+(\d+)\s+(\d+)\s+(\d+)\s/', $ppm, $header) !== 1) {
            throw new RuntimeException('Not a binary PPM image.');
        }

        $pixels = (int) $header[1] * (int) $header[2];
        if ($pixels === 0) {
            return 0.0;
        }

        $threshold = config('documents.color_threshold');
        $offset = strlen($header[0]);
        $end = min(strlen($ppm), $offset + $pixels * 3);
        $colored = 0;
        $inked = 0;

        for ($i = $offset; $i + 2 < $end; $i += 3) {
            $r = ord($ppm[$i]);
            $g = ord($ppm[$i + 1]);
            $b = ord($ppm[$i + 2]);

            if (max($r, $g, $b) - min($r, $g, $b) > $threshold) {
                $colored++;
            }
            if (min($r, $g, $b) < self::PAPER_WHITE) {
                $inked++;
            }
        }

        $share = $colored / $pixels < config('documents.min_color_area') ? $colored : max($colored, $inked);

        return round($share / $pixels, 4);
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command): void
    {
        $result = Process::timeout(120)->run($command);

        if ($result->failed()) {
            throw new RuntimeException("{$command[0]} failed: ".trim($result->errorOutput()));
        }
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    private function withTempDir(callable $callback): mixed
    {
        $dir = storage_path('app/tmp/pdf-'.Str::uuid());
        File::ensureDirectoryExists($dir);

        try {
            return $callback($dir);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
