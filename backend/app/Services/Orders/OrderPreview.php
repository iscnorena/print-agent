<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Services\Documents\PdfTools;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * One JPEG with the first sheets of the order as they will print (gray pages
 * in gray, landscape ones as they are), marked "VISTA PREVIA" so it cannot pass for the real thing.
 */
class OrderPreview
{
    private const MAX_SHEETS = 6;

    /** Sides of a letter sheet. */
    private const SHORT = 300;

    private const LONG = 388;

    private const GAP = 16;

    public function __construct(private PdfTools $pdfTools) {}

    public function render(Order $order, OrderPricer $pricer): string
    {
        $disk = Storage::disk(config('printing.disk'));
        $sheets = [];
        $total = 0;

        foreach ($pricer->printables($order) as $printable) {
            foreach ($printable->areas as $index => $area) {
                $total++;
                if (count($sheets) < self::MAX_SHEETS) {
                    $sheets[] = [$disk->path($printable->path), $index + 1, ! $order->color];
                }
            }
        }

        $thumbs = array_map(fn (array $sheet): GdImage => imagecreatefromstring($this->pdfTools->renderPage($sheet[0], $sheet[1], 40, $sheet[2])), $sheets);
        $portrait = array_filter($thumbs, fn (GdImage $thumb): bool => imagesx($thumb) <= imagesy($thumb));
        // Spaces lie down only when every sheet does; mixed, the landscape ones go smaller, never squashed.
        [$cellWidth, $cellHeight] = $thumbs !== [] && $portrait === [] ? [self::LONG, self::SHORT] : [self::SHORT, self::LONG];

        $cols = min(3, max(1, count($sheets)));
        $rows = (int) ceil(count($sheets) / $cols);
        $more = $total - count($sheets);
        $footer = $more > 0 ? 40 : 0;

        $canvas = imagecreatetruecolor(
            $cols * $cellWidth + ($cols + 1) * self::GAP,
            $rows * $cellHeight + ($rows + 1) * self::GAP + $footer,
        );
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 226, 229, 234));
        $border = imagecolorallocate($canvas, 180, 186, 196);

        foreach ($thumbs as $i => $thumb) {
            $scale = min($cellWidth / imagesx($thumb), $cellHeight / imagesy($thumb));
            $width = (int) round(imagesx($thumb) * $scale);
            $height = (int) round(imagesy($thumb) * $scale);
            $x = self::GAP + ($i % $cols) * ($cellWidth + self::GAP) + intdiv($cellWidth - $width, 2);
            $y = self::GAP + intdiv($i, $cols) * ($cellHeight + self::GAP) + intdiv($cellHeight - $height, 2);

            imagecopyresampled($canvas, $thumb, $x, $y, 0, 0, $width, $height, imagesx($thumb), imagesy($thumb));
            imagerectangle($canvas, $x, $y, $x + $width - 1, $y + $height - 1, $border);
            self::watermark($canvas, $x + $width / 2, $y + $height / 2, $width, $order->business->watermarkText());
            imagedestroy($thumb);
        }

        if ($more > 0) {
            $text = $more === 1 ? '+ 1 hoja más' : "+ {$more} hojas más";
            imagettftext($canvas, 14, 0, self::GAP, imagesy($canvas) - 14, imagecolorallocate($canvas, 60, 66, 78), resource_path('fonts/DejaVuSans-Bold.ttf'), $text);
        }

        ob_start();
        imagejpeg($canvas, null, 82);
        imagedestroy($canvas);

        return (string) ob_get_clean();
    }

    /**
     * "VISTA PREVIA" and the business's text across a sheet, diagonal and half transparent.
     */
    private static function watermark(GdImage $canvas, float $centerX, float $centerY, int $sheetWidth, string $businessText): void
    {
        $font = resource_path('fonts/DejaVuSans-Bold.ttf');
        $angle = 35.0;
        $color = imagecolorallocatealpha($canvas, 200, 21, 122, 70);

        // Each line as big as fits along the diagonal, the second one a bit smaller.
        $lines = [['VISTA PREVIA', 26, -18], [$businessText, 15, 18]];

        foreach ($lines as [$text, $maxSize, $offset]) {
            $size = self::fitSize($font, $text, $maxSize, min($sheetWidth, self::SHORT) * 0.95);
            $box = imagettfbbox($size, 0, $font, $text);
            $width = $box[2] - $box[0];

            // Start point so the line is centred, shifted across the diagonal by $offset.
            $radians = deg2rad($angle);
            $startX = $centerX - cos($radians) * $width / 2 + sin($radians) * $offset;
            $startY = $centerY + sin($radians) * $width / 2 + cos($radians) * $offset;

            imagettftext($canvas, $size, $angle, (int) round($startX), (int) round($startY), $color, $font, $text);
        }
    }

    /**
     * Largest font size, up to $maxSize, that keeps the text within $maxWidth pixels.
     */
    private static function fitSize(string $font, string $text, int $maxSize, float $maxWidth): int
    {
        for ($size = $maxSize; $size > 7; $size--) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($maxWidth >= $box[2] - $box[0]) {
                return $size;
            }
        }

        return 7;
    }
}
