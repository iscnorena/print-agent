<?php

namespace App\Services\Documents;

use App\Exceptions\MediaRejected;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Joins, cuts, rotates and numbers PDFs with qpdf, for the counter's PDF tools.
 * Text and vectors stay as they are: nothing is redrawn.
 */
class PdfEditor
{
    /** qpdf finished, with warnings about a slightly broken file it could still fix. */
    private const WARNINGS = 3;

    public const ANGLES = [90, 180, 270];

    /**
     * One PDF with all the pages of the given ones, in that order.
     *
     * @param  non-empty-list<string>  $paths
     *
     * @throws MediaRejected when one of them is damaged or asks for a password
     */
    public function merge(array $paths): string
    {
        return $this->run(fn (string $target): array => [config('documents.qpdf'), '--empty', '--pages', ...$paths, '--', $target]);
    }

    /**
     * Only the given pages, in the given order.
     *
     * @param  non-empty-list<int>  $pages
     *
     * @throws MediaRejected
     */
    public function extract(string $path, array $pages): string
    {
        return $this->run(fn (string $target): array => [config('documents.qpdf'), '--empty', '--pages', $path, self::range($pages), '--', $target]);
    }

    /**
     * The same document with some pages turned clockwise.
     *
     * @param  array<int, int>  $angles  [page => 90, 180 or 270]
     *
     * @throws MediaRejected
     */
    public function rotate(string $path, array $angles): string
    {
        $byAngle = [];
        foreach ($angles as $page => $angle) {
            if (in_array($angle, self::ANGLES, true)) {
                $byAngle[$angle][] = (int) $page;
            }
        }
        $options = [];
        foreach ($byAngle as $angle => $pages) {
            $options[] = "--rotate=+{$angle}:".self::range($pages);
        }

        return $this->run(fn (string $target): array => [config('documents.qpdf'), $path, $target, ...$options]);
    }

    /**
     * The same document with another one's pages drawn over it, page by page.
     *
     * @param  string  $overlay  the PDF to put on top, with pages the size of the document's
     *
     * @throws MediaRejected
     */
    public function stamp(string $path, string $overlay): string
    {
        return $this->run(function (string $target) use ($path, $overlay): array {
            $overlayPath = dirname($target).'/overlay.pdf';
            File::put($overlayPath, $overlay);

            return [config('documents.qpdf'), $path, '--overlay', $overlayPath, '--', $target];
        });
    }

    /**
     * "1-3,5" for [1, 2, 3, 5], keeping the order given.
     *
     * @param  list<int>  $pages
     */
    public static function range(array $pages): string
    {
        $parts = [];
        $start = $end = null;
        foreach ($pages as $page) {
            if ($end !== null && $page === $end + 1) {
                $end = $page;

                continue;
            }
            if ($start !== null) {
                $parts[] = $start === $end ? (string) $start : "{$start}-{$end}";
            }
            $start = $end = $page;
        }
        if ($start !== null) {
            $parts[] = $start === $end ? (string) $start : "{$start}-{$end}";
        }

        return implode(',', $parts);
    }

    /**
     * @param  callable(string): list<string>  $command  given the file to write
     *
     * @throws MediaRejected
     */
    private function run(callable $command): string
    {
        $dir = storage_path('app/tmp/qpdf-'.Str::uuid());
        File::ensureDirectoryExists($dir);
        $target = "{$dir}/result.pdf";

        try {
            $result = Process::timeout(120)->run($command($target));
            if (($result->exitCode() !== 0 && $result->exitCode() !== self::WARNINGS) || ! is_file($target)) {
                throw str_contains(strtolower($result->errorOutput()), 'password')
                    ? MediaRejected::passwordProtected()
                    : MediaRejected::damaged();
            }

            return (string) file_get_contents($target);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
