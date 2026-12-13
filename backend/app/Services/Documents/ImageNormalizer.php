<?php

namespace App\Services\Documents;

use App\Exceptions\MediaRejected;
use GdImage;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\RuntimeException as ProcessFailed;

/**
 * Photos in any format a phone sends become JPEG or PNG, the two the sheets
 * are made of: iPhone HEIC/HEIF (with libheif's heif-convert), WEBP and AVIF
 * (with GD). It also measures each photo upright, for the low resolution warning.
 */
class ImageNormalizer
{
    public const JPEG = 'jpeg';

    public const PNG = 'png';

    public const WEBP = 'webp';

    public const AVIF = 'avif';

    public const HEIC = 'heic';

    /** Photos above this many pixels (million) would need too much memory to open. */
    public const MAX_MEGAPIXELS = 60;

    /** ISO media brands (the "ftyp" box) of HEIC/HEIF and AVIF files. */
    private const HEIF_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'];

    private const AVIF_BRANDS = ['avif', 'avis'];

    /**
     * The photo ready for the sheets, with its size as it is seen (EXIF rotation applied).
     *
     * @return array{contents: string, extension: string, mime: string, width: int, height: int}
     *
     * @throws MediaRejected when it is not a photo or cannot be read
     */
    public function normalize(string $contents): array
    {
        $format = self::detect($contents) ?? throw MediaRejected::damaged();

        $contents = match ($format) {
            self::JPEG, self::PNG => $contents,
            self::WEBP => $this->withGd($contents) ?? throw MediaRejected::photoNotConverted(),
            self::AVIF => $this->withGd($contents) ?? $this->withLibheif($contents),
            self::HEIC => $this->withLibheif($contents),
        };

        $size = @getimagesizefromstring($contents);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw MediaRejected::damaged();
        }

        if (self::MAX_MEGAPIXELS * 1_000_000 < $size[0] * $size[1]) {
            throw MediaRejected::photoTooBig();
        }

        [$width, $height] = [$size[0], $size[1]];
        $png = $size[2] === IMAGETYPE_PNG;
        if (! $png && in_array(self::orientation($contents), [5, 6, 7, 8], true)) {
            [$width, $height] = [$height, $width];
        }

        return [
            'contents' => $contents,
            'extension' => $png ? 'png' : 'jpg',
            'mime' => $png ? 'image/png' : 'image/jpeg',
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Any photo as an upright JPEG on white, whole, its longer side at most that many pixels.
     *
     * @throws MediaRejected when it is not a photo or cannot be read
     */
    public function jpeg(string $contents, int $maxPixels): string
    {
        self::allowMemory();
        $contents = $this->normalize($contents)['contents'];
        $source = @imagecreatefromstring($contents) ?: throw MediaRejected::damaged();
        $turn = [3 => 180, 6 => 270, 8 => 90][self::orientation($contents)] ?? 0;
        if ($turn !== 0) {
            $source = imagerotate($source, $turn, 0) ?: $source;
        }

        $scale = min(1, $maxPixels / max(imagesx($source), imagesy($source)));
        $width = max(1, (int) round(imagesx($source) * $scale));
        $height = max(1, (int) round(imagesy($source) * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        imagejpeg($canvas, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * Opening a 48-megapixel phone photo takes about 250 MB, more than PHP's usual limit.
     */
    public static function allowMemory(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < 1024 ** 3) {
            ini_set('memory_limit', '1G');
        }
    }

    /**
     * What the bytes really are, whatever the name or MIME type says.
     */
    public static function detect(string $contents): ?string
    {
        if (str_starts_with($contents, "\xFF\xD8\xFF")) {
            return self::JPEG;
        }
        if (str_starts_with($contents, "\x89PNG\r\n\x1A\n")) {
            return self::PNG;
        }
        if (str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP') {
            return self::WEBP;
        }
        if (substr($contents, 4, 4) === 'ftyp') {
            $brand = substr($contents, 8, 4);

            return match (true) {
                in_array($brand, self::AVIF_BRANDS, true) => self::AVIF,
                in_array($brand, self::HEIF_BRANDS, true) => self::HEIC,
                default => null,
            };
        }

        return null;
    }

    /**
     * EXIF orientation of a JPEG (1 = upright).
     */
    public static function orientation(string $jpeg): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $jpeg);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return (int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1);
    }

    /**
     * WEBP and AVIF through GD, as JPEG on white (they may be transparent).
     */
    private function withGd(string $contents): ?string
    {
        // Measured before opening: decoding needs about 5 bytes per pixel.
        $size = @getimagesizefromstring($contents);
        if ($size !== false && self::MAX_MEGAPIXELS * 1_000_000 < $size[0] * $size[1]) {
            throw MediaRejected::photoTooBig();
        }
        self::allowMemory();

        $image = @imagecreatefromstring($contents);
        if (! $image instanceof GdImage) {
            return null;
        }

        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        ob_start();
        imagejpeg($flat, null, 92);

        return (string) ob_get_clean();
    }

    /**
     * HEIC/HEIF (and AVIF when GD cannot) with libheif; it writes the photo already upright.
     */
    private function withLibheif(string $contents): string
    {
        $dir = storage_path('app/tmp/heif-'.Str::uuid());
        File::ensureDirectoryExists($dir);
        $source = "{$dir}/foto.heic";
        $target = "{$dir}/foto.jpg";
        File::put($source, $contents);

        try {
            $result = Process::path($dir)
                ->timeout((int) config('documents.convert_timeout'))
                ->run([config('documents.heif_convert'), '-q', '92', $source, $target]);

            if (! $result->successful() || ! is_file($target) || filesize($target) === 0) {
                logger()->warning('HEIF conversion failed', ['exit' => $result->exitCode(), 'error' => Str::limit($result->errorOutput(), 300)]);

                throw MediaRejected::photoNotConverted();
            }

            return (string) file_get_contents($target);
        } catch (ProcessTimedOutException|ProcessFailed $e) {
            // Timed out, or heif-convert is not installed (libheif-examples).
            logger()->warning('HEIF conversion could not run', ['error' => Str::limit($e->getMessage(), 300)]);

            throw MediaRejected::photoNotConverted();
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
