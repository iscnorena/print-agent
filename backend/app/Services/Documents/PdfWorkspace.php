<?php

namespace App\Services\Documents;

use App\Models\Business;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Where the counter's PDF tools keep their files between steps (the PDF to
 * rotate, the result to download or print). Each shop has its own folder and
 * files go away after a couple of hours.
 */
class PdfWorkspace
{
    public const HOURS = 2;

    /**
     * Keep a PDF and return the token that finds it again.
     */
    public function put(Business $business, string $contents, string $name): string
    {
        $this->prune();

        $token = (string) Str::uuid();
        $dir = $this->dir($business, $token);
        File::ensureDirectoryExists($dir);
        file_put_contents("{$dir}/file.pdf", $contents);
        file_put_contents("{$dir}/name.txt", self::cleanName($name));

        return $token;
    }

    /**
     * The file's path, or null when it is not this shop's or is gone.
     */
    public function path(Business $business, string $token): ?string
    {
        if (! Str::isUuid($token)) {
            return null;
        }
        $path = $this->dir($business, $token).'/file.pdf';

        return is_file($path) && filemtime($path) > now()->subHours(self::HOURS)->getTimestamp() ? $path : null;
    }

    public function name(Business $business, string $token): string
    {
        $file = $this->dir($business, $token).'/name.txt';

        return is_file($file) ? (string) file_get_contents($file) : 'documento.pdf';
    }

    /**
     * Throw away what is older than the time limit, of every shop.
     */
    public function prune(): void
    {
        $limit = now()->subHours(self::HOURS)->getTimestamp();
        foreach (glob(storage_path('app/pdf-tools/*/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < $limit) {
                File::deleteDirectory($dir);
            }
        }
    }

    /**
     * "Tarea final.pdf": a safe file name that ends in .pdf.
     */
    public static function cleanName(string $name): string
    {
        $name = trim(Str::of($name)->replaceMatches('/[\\\\\/:*?"<>|\x00-\x1F]/', '')->squish()->limit(120, '')->toString());
        $name = preg_replace('/\.pdf$/i', '', $name) ?: 'documento';

        return "{$name}.pdf";
    }

    private function dir(Business $business, string $token): string
    {
        return storage_path("app/pdf-tools/{$business->id}/{$token}");
    }
}
