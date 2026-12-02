<?php

namespace App\Services\Documents;

use App\Exceptions\MediaRejected;
use FPDF;
use GdImage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Places photos N per letter-size sheet, whole (never cropped), and returns
 * the sheets as one PDF ready to print.
 */
class ImageSheetComposer
{
    private const PAGE_WIDTH = 215.9;

    private const PAGE_HEIGHT = 279.4;

    /** Around the sheet: ink tank printers cannot print the last ~3 mm of the paper. */
    private const MARGIN = 4.0;

    /** Between photos: just enough to cut them apart. */
    private const GAP = 1.5;

    /**
     * @param  list<string>  $imagePaths  local files, JPEG or PNG
     */
    public function compose(array $imagePaths, int $perSheet): string
    {
        [$cols] = self::grid($perSheet);
        [$cellWidth, $cellHeight] = self::cellSize($perSheet);

        $pdf = new FPDF('P', 'mm', [self::PAGE_WIDTH, self::PAGE_HEIGHT]);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0);

        $dir = storage_path('app/tmp/sheets-'.Str::uuid());
        File::ensureDirectoryExists($dir);

        try {
            foreach (array_values($imagePaths) as $index => $path) {
                $slot = $index % $perSheet;
                if ($slot === 0) {
                    $pdf->AddPage();
                }

                $image = self::load($path);
                // Turn the photo when that lets it fill more of its cell.
                if ((imagesx($image) > imagesy($image)) !== ($cellWidth > $cellHeight)) {
                    $image = imagerotate($image, 90, 0);
                }

                $jpeg = "{$dir}/{$index}.jpg";
                imagejpeg($image, $jpeg, 88);

                $scale = min($cellWidth / imagesx($image), $cellHeight / imagesy($image));
                $width = imagesx($image) * $scale;
                $height = imagesy($image) * $scale;
                $x = self::MARGIN + ($slot % $cols) * ($cellWidth + self::GAP) + ($cellWidth - $width) / 2;
                $y = self::MARGIN + intdiv($slot, $cols) * ($cellHeight + self::GAP) + ($cellHeight - $height) / 2;

                $pdf->Image($jpeg, $x, $y, $width, $height, 'JPG');
            }

            return $pdf->Output('S');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Columns and rows for N photos on a portrait sheet: 2 → 1×2, 4 → 2×2, 6 → 2×3, 9 → 3×3, 10 → 2×5.
     *
     * @return array{int, int}
     */
    public static function grid(int $perSheet): array
    {
        if ($perSheet === 10) {
            return [2, 5];
        }

        $cols = max(1, (int) floor(sqrt($perSheet)));

        return [$cols, (int) ceil($perSheet / $cols)];
    }

    /**
     * Size in mm of each photo's space on the sheet, as [width, height].
     *
     * @return array{float, float}
     */
    public static function cellSize(int $perSheet): array
    {
        [$cols, $rows] = self::grid($perSheet);

        return [
            (self::PAGE_WIDTH - 2 * self::MARGIN - ($cols - 1) * self::GAP) / $cols,
            (self::PAGE_HEIGHT - 2 * self::MARGIN - ($rows - 1) * self::GAP) / $rows,
        ];
    }

    /**
     * Dots per inch a photo of this size gets on the sheet: whole, turned to fit best
     * (as compose() places it), so its long side goes along the space's long side.
     */
    public static function dpi(int $width, int $height, int $perSheet): float
    {
        [$cellWidth, $cellHeight] = self::cellSize($perSheet);
        $mmPerPixel = min(max($cellWidth, $cellHeight) / max($width, $height), min($cellWidth, $cellHeight) / max(1, min($width, $height)));

        return 25.4 / $mmPerPixel;
    }

    /**
     * Sheets needed for a number of photos.
     */
    public static function sheets(int $images, int $perSheet): int
    {
        return (int) ceil($images / max(1, $perSheet));
    }

    /**
     * Load a photo upright (phones store the rotation in EXIF) on a white background.
     */
    private static function load(string $path): GdImage
    {
        $contents = (string) file_get_contents($path);
        $image = @imagecreatefromstring($contents) ?: throw MediaRejected::damaged();

        if (function_exists('exif_read_data') && str_starts_with($contents, "\xFF\xD8")) {
            $orientation = @exif_read_data($path)['Orientation'] ?? 1;
            $image = match ((int) $orientation) {
                3 => imagerotate($image, 180, 0),
                6 => imagerotate($image, -90, 0),
                8 => imagerotate($image, 90, 0),
                default => $image,
            };
        }

        // PNG transparency prints white, not black.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return $flat;
    }
}
