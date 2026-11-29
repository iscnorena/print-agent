<?php

namespace App\Services\Orders;

use App\Enums\PageClass;
use App\Models\Order;
use App\Services\Documents\PdfTools;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * One JPEG with the first sheets of the order as they will print (gray pages
 * in gray), marked "VISTA PREVIA" so it cannot pass for the real thing.
 */
class OrderPreview
{
    private const MAX_SHEETS = 6;

    private const THUMB_WIDTH = 300;

    private const THUMB_HEIGHT = 388;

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
                    $sheets[] = [$disk->path($printable->path), $index + 1, ! PageClass::of($area, (bool) $order->color)->printsInColor()];
                }
            }
        }

        $cols = min(3, max(1, count($sheets)));
        $rows = (int) ceil(count($sheets) / $cols);
        $more = $total - count($sheets);
        $footer = $more > 0 ? 40 : 0;

        $canvas = imagecreatetruecolor(
            $cols * self::THUMB_WIDTH + ($cols + 1) * self::GAP,
            $rows * self::THUMB_HEIGHT + ($rows + 1) * self::GAP + $footer,
        );
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 226, 229, 234));
        $border = imagecolorallocate($canvas, 180, 186, 196);

        foreach ($sheets as $i => [$path, $page, $gray]) {
            $thumb = imagecreatefromstring($this->pdfTools->renderPage($path, $page, 40, $gray));
            $x = self::GAP + ($i % $cols) * (self::THUMB_WIDTH + self::GAP);
            $y = self::GAP + intdiv($i, $cols) * (self::THUMB_HEIGHT + self::GAP);

            imagecopyresampled($canvas, $thumb, $x, $y, 0, 0, self::THUMB_WIDTH, self::THUMB_HEIGHT, imagesx($thumb), imagesy($thumb));
            imagerectangle($canvas, $x, $y, $x + self::THUMB_WIDTH - 1, $y + self::THUMB_HEIGHT - 1, $border);
            self::watermark($canvas, $x, $y, $order->business->watermarkText());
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
    private static function watermark(GdImage $canvas, int $x, int $y, string $businessText): void
    {
        $font = resource_path('fonts/DejaVuSans-Bold.ttf');
        $angle = 35.0;
        $color = imagecolorallocatealpha($canvas, 200, 21, 122, 70);
        $centerX = $x + self::THUMB_WIDTH / 2;
        $centerY = $y + self::THUMB_HEIGHT / 2;

        // Each line as big as fits along the diagonal, the second one a bit smaller.
        $lines = [['VISTA PREVIA', 26, -18], [$businessText, 15, 18]];

        foreach ($lines as [$text, $maxSize, $offset]) {
            $size = self::fitSize($font, $text, $maxSize, self::THUMB_WIDTH * 0.95);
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
