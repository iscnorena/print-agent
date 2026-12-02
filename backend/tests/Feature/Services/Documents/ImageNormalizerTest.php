<?php

use App\Exceptions\MediaRejected;
use App\Services\Documents\ImageNormalizer;
use App\Services\Documents\ImageSheetComposer;
use Illuminate\Support\Facades\File;

/**
 * A JPEG that says "turned 90°" in its EXIF, like a phone photo taken upright.
 */
function rotatedJpeg(int $width, int $height): string
{
    $jpeg = photoJpeg(10, 200, 10, $width, $height);
    // TIFF header (little endian), one IFD entry: Orientation (0x0112), SHORT, 1, value 6.
    $tiff = "II*\x00\x08\x00\x00\x00"."\x01\x00"."\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"."\x00\x00\x00\x00";
    $exif = "Exif\x00\x00".$tiff;

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

function webp(int $width, int $height, bool $transparent = false): string
{
    $image = imagecreatetruecolor($width, $height);
    if ($transparent) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    } else {
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 60, 200));
    }
    ob_start();
    imagewebp($image, null, 90);

    return (string) ob_get_clean();
}

const HEIC_HEADER = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic";

it('recognises photos by their bytes, not their name', function (string $contents, ?string $format) {
    expect(ImageNormalizer::detect($contents))->toBe($format);
})->with([
    'JPEG' => [fn () => photoJpeg(1, 2, 3), ImageNormalizer::JPEG],
    'PNG' => ["\x89PNG\r\n\x1A\nrest", ImageNormalizer::PNG],
    'WEBP' => ['RIFF1234WEBPVP8 ', ImageNormalizer::WEBP],
    'iPhone HEIC' => [HEIC_HEADER, ImageNormalizer::HEIC],
    'AVIF' => ["\x00\x00\x00\x1CftypavifEND", ImageNormalizer::AVIF],
    'a video (MP4)' => ["\x00\x00\x00\x18ftypisom", null],
    'a PDF' => ['%PDF-1.7', null],
]);

it('keeps JPEG as it came and measures it upright', function () {
    $jpeg = rotatedJpeg(400, 300);

    $photo = app(ImageNormalizer::class)->normalize($jpeg);

    expect($photo['contents'])->toBe($jpeg)
        ->and($photo)->extension->toBe('jpg')->mime->toBe('image/jpeg')
        ->and([$photo['width'], $photo['height']])->toBe([300, 400]);
});

it('turns WEBP into JPEG, transparency on white', function () {
    $photo = app(ImageNormalizer::class)->normalize(webp(50, 40, transparent: true));

    $image = imagecreatefromstring($photo['contents']);
    expect(ImageNormalizer::detect($photo['contents']))->toBe(ImageNormalizer::JPEG)
        ->and($photo)->extension->toBe('jpg')->width->toBe(50)->height->toBe(40)
        ->and(imagecolorsforindex($image, imagecolorat($image, 25, 20))['red'])->toBeGreaterThan(240);
});

it('turns iPhone HEIC into JPEG with libheif', function () {
    $dir = fakeHeifConvert(photoJpeg(200, 10, 10, 300, 500));

    $photo = app(ImageNormalizer::class)->normalize(HEIC_HEADER.'hevc data');

    expect($photo)->extension->toBe('jpg')->width->toBe(300)->height->toBe(500);
    File::deleteDirectory($dir);
});

it('asks for the photo another way when HEIC cannot be read', function () {
    config(['documents.heif_convert' => '/nonexistent/heif-convert']);

    app(ImageNormalizer::class)->normalize(HEIC_HEADER.'hevc data');
})->throws(MediaRejected::class, 'No pude abrir esa foto. ¿Me la mandas como foto (no como documento) o en JPG?');

it('converts a real HEIC photo when libheif is installed', function () {
    $tool = trim((string) shell_exec('command -v heif-enc 2>/dev/null'));
    if ($tool === '' || trim((string) shell_exec('command -v heif-convert 2>/dev/null')) === '') {
        $this->markTestSkipped('libheif-examples is not installed here.');
    }
    $dir = storage_path('app/tmp/real-heif-'.uniqid());
    File::ensureDirectoryExists($dir);
    file_put_contents("{$dir}/in.jpg", photoJpeg(200, 10, 10, 320, 240));
    shell_exec("heif-enc -q 80 -o {$dir}/foto.heic {$dir}/in.jpg 2>/dev/null");

    $photo = app(ImageNormalizer::class)->normalize((string) file_get_contents("{$dir}/foto.heic"));

    expect($photo)->width->toBe(320)->height->toBe(240);
    File::deleteDirectory($dir);
});

it('rejects bytes that are not a photo', function () {
    app(ImageNormalizer::class)->normalize('MZ executable');
})->throws(MediaRejected::class, 'parece dañado');

it('knows how sharp a photo prints at each size', function (int $width, int $height, int $perSheet, int $min, int $max) {
    expect(ImageSheetComposer::dpi($width, $height, $perSheet))->toBeGreaterThan($min)->toBeLessThan($max);
})->with([
    // WhatsApp's usual 1600 px photo: fine even on a whole sheet.
    'WhatsApp photo, whole sheet' => [1600, 1200, 1, 140, 160],
    'same photo turned' => [1200, 1600, 1, 140, 160],
    // A 640 px picture from the web is blurry on a whole sheet, fine 9 per sheet.
    'small picture, whole sheet' => [640, 480, 1, 50, 70],
    'small picture, 9 per sheet' => [640, 480, 9, 170, 200],
]);
