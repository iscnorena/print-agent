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
            self::watermark($canvas, $x, $y);
            imagedestroy($thumb);
        }

        if ($more > 0) {
            $text = $more === 1 ? '+ 1 hoja mas' : "+ {$more} hojas mas";
            imagestring($canvas, 5, self::GAP, imagesy($canvas) - 30, $text, imagecolorallocate($canvas, 60, 66, 78));
        }

        ob_start();
        imagejpeg($canvas, null, 82);
        imagedestroy($canvas);

        return (string) ob_get_clean();
    }

    /**
     * "VISTA PREVIA" across a sheet, half transparent.
     */
    private static function watermark(GdImage $canvas, int $x, int $y): void
    {
        $text = 'VISTA PREVIA';
        $small = imagecreatetruecolor(imagefontwidth(5) * strlen($text) + 8, imagefontheight(5) + 6);
        $white = imagecolorallocate($small, 255, 255, 255);
        imagefill($small, 0, 0, $white);
        imagecolortransparent($small, $white);
        imagestring($small, 5, 4, 3, $text, imagecolorallocate($small, 200, 21, 122));

        $width = (int) (self::THUMB_WIDTH * 0.9);
        $height = (int) ($width * imagesy($small) / imagesx($small));
        $large = imagecreatetruecolor($width, $height);
        imagefill($large, 0, 0, $white2 = imagecolorallocate($large, 255, 255, 255));
        imagecolortransparent($large, $white2);
        imagecopyresized($large, $small, 0, 0, 0, 0, $width, $height, imagesx($small), imagesy($small));

        $rotated = imagerotate($large, 35, $white2);
        imagecolortransparent($rotated, imagecolorat($rotated, 0, 0));

        imagecopymerge(
            $canvas, $rotated,
            $x + intdiv(self::THUMB_WIDTH - imagesx($rotated), 2), $y + intdiv(self::THUMB_HEIGHT - imagesy($rotated), 2),
            0, 0, imagesx($rotated), imagesy($rotated), 45,
        );

        imagedestroy($small);
        imagedestroy($large);
        imagedestroy($rotated);
    }
}
