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

    /** Longest side kept, in pixels: 300 dpi on a whole letter sheet. More only makes the PDF heavy. */
    private const MAX_PIXELS = 3300;

    /** Clear space between the photos and the shop's legend. */
    private const LEGEND_GAP = 2.0;

    /** Between photos: just enough to cut them apart. */
    private const GAP = 1.5;

    /** A photo is turned only when it comes out at least this much bigger: an almost square one stays upright. */
    private const WORTH_TURNING = 1.2;

    /**
     * @param  list<string>  $imagePaths  local files, JPEG or PNG
     * @param  ShopLegend|null  $legend  at the foot of each sheet; the photos shrink a little to make room, whole as always
     */
    public function compose(array $imagePaths, int $perSheet, ?ShopLegend $legend = null): string
    {
        ImageNormalizer::allowMemory();

        $foot = $legend !== null ? ShopLegend::HEIGHT + self::LEGEND_GAP : self::MARGIN;

        $pdf = new FPDF('P', 'mm', [self::PAGE_WIDTH, self::PAGE_HEIGHT]);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0);

        $dir = storage_path('app/tmp/sheets-'.Str::uuid());
        File::ensureDirectoryExists($dir);

        try {
            foreach (array_chunk(array_values($imagePaths), max(1, $perSheet)) as $page => $paths) {
                [$cols] = self::grid($perSheet);
                [$cellWidth, $cellHeight] = self::cellSize($perSheet, self::PAGE_HEIGHT - $foot);
                $images = array_map(self::load(...), $paths);

                // All of them on their side: the sheet goes landscape instead, so the legend reads the same way, below them.
                $landscape = $legend !== null
                    && array_filter($images, fn (GdImage $image): bool => ! self::turns(imagesx($image), imagesy($image), $cellWidth, $cellHeight)) === [];
                if ($landscape) {
                    [$cols, $cellWidth, $cellHeight] = self::landscapeCells($perSheet, $foot);
                }
                $pdf->AddPage($landscape ? 'L' : 'P');
                $legend?->draw($pdf);

                foreach ($images as $slot => $image) {
                    if (! $landscape && self::turns(imagesx($image), imagesy($image), $cellWidth, $cellHeight)) {
                        $image = imagerotate($image, 90, 0);
                    }

                    $jpeg = "{$dir}/{$page}-{$slot}.jpg";
                    imagejpeg($image, $jpeg, 88);

                    $scale = min($cellWidth / imagesx($image), $cellHeight / imagesy($image));
                    $width = imagesx($image) * $scale;
                    $height = imagesy($image) * $scale;
                    $x = self::MARGIN + ($slot % $cols) * ($cellWidth + self::GAP) + ($cellWidth - $width) / 2;
                    $y = self::MARGIN + intdiv($slot, $cols) * ($cellHeight + self::GAP) + ($cellHeight - $height) / 2;

                    $pdf->Image($jpeg, $x, $y, $width, $height, 'JPG');
                    unset($images[$slot], $image);
                }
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
     * @param  float  $bottom  where the photos must end
     * @return array{float, float}
     */
    public static function cellSize(int $perSheet, float $bottom = self::PAGE_HEIGHT - self::MARGIN): array
    {
        [$cols, $rows] = self::grid($perSheet);

        return [
            (self::PAGE_WIDTH - 2 * self::MARGIN - ($cols - 1) * self::GAP) / $cols,
            ($bottom - self::MARGIN - ($rows - 1) * self::GAP) / $rows,
        ];
    }

    /**
     * The same spaces on a landscape sheet: columns, and the size in mm of each.
     *
     * @param  float  $foot  kept clear at the bottom
     * @return array{int, float, float}
     */
    private static function landscapeCells(int $perSheet, float $foot): array
    {
        [$rows, $cols] = self::grid($perSheet);

        return [
            $cols,
            (self::PAGE_HEIGHT - 2 * self::MARGIN - ($cols - 1) * self::GAP) / $cols,
            (self::PAGE_WIDTH - self::MARGIN - $foot - ($rows - 1) * self::GAP) / $rows,
        ];
    }

    /**
     * Whether a photo goes on its side, to fill clearly more of its space.
     */
    public static function turns(int $width, int $height, float $cellWidth, float $cellHeight): bool
    {
        return min($cellWidth / $height, $cellHeight / $width) >= self::WORTH_TURNING * min($cellWidth / $width, $cellHeight / $height);
    }

    /**
     * Dots per inch a photo of this size gets on the sheet: whole, upright or
     * turned as compose() places it.
     */
    public static function dpi(int $width, int $height, int $perSheet): float
    {
        [$cellWidth, $cellHeight] = self::cellSize($perSheet);
        [$width, $height] = [max(1, $width), max(1, $height)];
        if (self::turns($width, $height, $cellWidth, $cellHeight)) {
            [$width, $height] = [$height, $width];
        }

        return 25.4 / min($cellWidth / $width, $cellHeight / $height);
    }

    /**
     * Whether a photo of this size would print blurry at N per sheet.
     */
    public static function isBlurry(int $width, int $height, int $perSheet): bool
    {
        return self::dpi($width, $height, $perSheet) < (float) config('documents.photo_min_dpi');
    }

    /**
     * The photos as they go on the sheets. With several per sheet, the copies are
     * more photos (10 copies of an invitation at 4 per sheet = 10 invitations on
     * 3 sheets). A single photo fills the last sheet with more of itself (those 10
     * come out as 12); different photos keep the empty spaces, since repeating one
     * of them would be a print nobody asked for. One per sheet stays as is: the
     * printer makes the copies.
     *
     * @template T
     *
     * @param  list<T>  $photos
     * @return list<T>
     */
    public static function layout(array $photos, int $perSheet, int $copies): array
    {
        if ($perSheet <= 1 || $photos === []) {
            return $photos;
        }

        $placed = [];
        foreach ($photos as $photo) {
            array_push($placed, ...array_fill(0, max(1, $copies), $photo));
        }

        if (count($photos) === 1) {
            $placed = array_fill(0, self::sheets(count($placed), $perSheet) * $perSheet, $photos[0]);
        }

        return $placed;
    }

    /**
     * Whether the copies are already on the sheets (several photos per sheet), so
     * the printer makes one of each.
     */
    public static function copiesOnSheets(int $perSheet): bool
    {
        return $perSheet > 1;
    }

    /**
     * How the photo sheets are named on quotes and at the counter: "1 foto",
     * "invitacion.jpg × 10, 4 por hoja", "3 fotos × 2, 4 por hoja".
     */
    public static function label(string $single, int $photos, int $perSheet, int $copies): string
    {
        $what = $photos === 1 ? $single : "{$photos} fotos";
        if (! self::copiesOnSheets($perSheet)) {
            return $photos === 1 ? $what : "{$what}, hoja completa";
        }

        return $what.($copies > 1 ? " × {$copies}" : '').", {$perSheet} por hoja";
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

        $longest = max(imagesx($image), imagesy($image));
        if ($longest > self::MAX_PIXELS) {
            $image = imagescale($image, max(1, (int) round(imagesx($image) * self::MAX_PIXELS / $longest)), max(1, (int) round(imagesy($image) * self::MAX_PIXELS / $longest)))
                ?: throw MediaRejected::damaged();
        }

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
