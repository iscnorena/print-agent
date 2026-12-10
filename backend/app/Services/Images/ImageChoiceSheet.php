<?php

namespace App\Services\Images;

use App\Exceptions\MediaRejected;
use App\Services\Documents\ImageNormalizer;
use GdImage;

/**
 * The results of an image search as one picture for WhatsApp, numbered so the
 * customer can say which one they want.
 */
class ImageChoiceSheet
{
    private const COLUMNS = 3;

    private const CELL = 340;

    private const GAP = 16;

    /**
     * @param  list<ImageChoice>  $choices
     */
    public function render(array $choices): string
    {
        ImageNormalizer::allowMemory();
        $rows = (int) ceil(count($choices) / self::COLUMNS);
        $columns = min(self::COLUMNS, count($choices));
        $canvas = imagecreatetruecolor(self::GAP + $columns * (self::CELL + self::GAP), self::GAP + $rows * (self::CELL + self::GAP));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 236, 239, 244));
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $badge = imagecolorallocate($canvas, 17, 24, 39);
        $font = resource_path('fonts/DejaVuSans-Bold.ttf');

        foreach ($choices as $index => $choice) {
            $x = self::GAP + ($index % self::COLUMNS) * (self::CELL + self::GAP);
            $y = self::GAP + intdiv($index, self::COLUMNS) * (self::CELL + self::GAP);
            imagefilledrectangle($canvas, $x, $y, $x + self::CELL - 1, $y + self::CELL - 1, $white);

            // One picture that does not download leaves its cell empty instead of losing the whole sheet.
            try {
                $image = @imagecreatefromstring($choice->thumbContents());
            } catch (MediaRejected) {
                $image = false;
            }
            if ($image instanceof GdImage) {
                $scale = min((self::CELL - 12) / imagesx($image), (self::CELL - 12) / imagesy($image));
                $width = (int) round(imagesx($image) * $scale);
                $height = (int) round(imagesy($image) * $scale);
                imagecopyresampled($canvas, $image, $x + intdiv(self::CELL - $width, 2), $y + intdiv(self::CELL - $height, 2), 0, 0, $width, $height, imagesx($image), imagesy($image));
            }

            imagefilledellipse($canvas, $x + 34, $y + 34, 52, 52, $badge);
            $number = (string) ($index + 1);
            $box = imagettfbbox(24, 0, $font, $number);
            imagettftext($canvas, 24, 0, $x + 34 - intdiv($box[2] - $box[0], 2), $y + 46, $white, $font, $number);
        }

        ob_start();
        imagejpeg($canvas, null, 85);

        return (string) ob_get_clean();
    }
}
