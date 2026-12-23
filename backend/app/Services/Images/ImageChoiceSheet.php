<?php

namespace App\Services\Images;

use App\Exceptions\MediaRejected;
use App\Services\Documents\ImageNormalizer;

/**
 * One result of an image search as a picture for WhatsApp: whole, as big as its
 * small copy allows, with the number the customer can choose it by.
 */
class ImageChoiceSheet
{
    private const CELL = 492;

    private const GAP = 16;

    /**
     * @throws MediaRejected when the picture does not download or open
     */
    public function render(ImageChoice $choice, int $number): string
    {
        ImageNormalizer::allowMemory();
        $image = @imagecreatefromstring($choice->thumbContents()) ?: throw MediaRejected::damaged();

        $canvas = imagecreatetruecolor(self::CELL + 2 * self::GAP, self::CELL + 2 * self::GAP);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 236, 239, 244));
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, self::GAP, self::GAP, self::GAP + self::CELL - 1, self::GAP + self::CELL - 1, $white);

        $scale = min((self::CELL - 12) / imagesx($image), (self::CELL - 12) / imagesy($image));
        $width = (int) round(imagesx($image) * $scale);
        $height = (int) round(imagesy($image) * $scale);
        imagecopyresampled($canvas, $image, self::GAP + intdiv(self::CELL - $width, 2), self::GAP + intdiv(self::CELL - $height, 2), 0, 0, $width, $height, imagesx($image), imagesy($image));

        $font = resource_path('fonts/DejaVuSans-Bold.ttf');
        $center = self::GAP + 34;
        imagefilledellipse($canvas, $center, $center, 52, 52, imagecolorallocate($canvas, 17, 24, 39));
        $size = $number < 10 ? 24 : 18;
        $box = imagettfbbox($size, 0, $font, (string) $number);
        imagettftext($canvas, $size, 0, $center - intdiv($box[2] - $box[0], 2), $center + intdiv($size, 2), $white, $font, (string) $number);

        ob_start();
        imagejpeg($canvas, null, 85);

        return (string) ob_get_clean();
    }
}
