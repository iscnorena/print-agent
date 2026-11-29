<?php

use App\Services\Documents\ImageSheetComposer;
use App\Services\Documents\PdfTools;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dir = storage_path('app/tmp/composer-test-'.uniqid());
    mkdir($this->dir, 0777, true);
});

afterEach(fn () => File::deleteDirectory($this->dir));

/**
 * @return list<string>
 */
function photoFiles(string $dir, int $count, string $contents): array
{
    return array_map(function (int $i) use ($dir, $contents): string {
        file_put_contents("{$dir}/{$i}.jpg", $contents);

        return "{$dir}/{$i}.jpg";
    }, range(1, $count));
}

it('lays out N photos per portrait sheet', function (int $perSheet, array $grid) {
    expect(ImageSheetComposer::grid($perSheet))->toBe($grid);
})->with([
    '1' => [1, [1, 1]],
    '2' => [2, [1, 2]],
    '4' => [4, [2, 2]],
    '6' => [6, [2, 3]],
    '9' => [9, [3, 3]],
    '10' => [10, [2, 5]],
    '12' => [12, [3, 4]],
]);

it('makes as many sheets as the photos need', function () {
    $pdf = app(ImageSheetComposer::class)->compose(photoFiles($this->dir, 5, photoJpeg(200, 30, 30)), 2);
    file_put_contents("{$this->dir}/out.pdf", $pdf);

    expect(app(PdfTools::class)->pageCount("{$this->dir}/out.pdf"))->toBe(3)
        ->and(ImageSheetComposer::sheets(5, 2))->toBe(3);
});

it('keeps photos whole: one landscape photo per sheet fills the width, not the page', function () {
    $pdf = app(ImageSheetComposer::class)->compose(photoFiles($this->dir, 1, photoJpeg(220, 20, 20, 800, 400)), 1);
    file_put_contents("{$this->dir}/out.pdf", $pdf);

    // Turned to portrait (400×800 ratio 1:2) inside a 200×263 mm cell: about 132×263 mm of 216×279.
    $area = app(PdfTools::class)->colorAreas("{$this->dir}/out.pdf")[0];
    expect($area)->toBeGreaterThan(0.45)->toBeLessThan(0.7);
});

it('prints transparent PNG backgrounds white', function () {
    $image = imagecreatetruecolor(100, 100);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagepng($image, "{$this->dir}/clear.png");

    $pdf = app(ImageSheetComposer::class)->compose(["{$this->dir}/clear.png"], 1);
    file_put_contents("{$this->dir}/out.pdf", $pdf);

    $page = imagecreatefromstring(app(PdfTools::class)->renderPage("{$this->dir}/out.pdf", 1, 20));
    expect(imagecolorsforindex($page, imagecolorat($page, intdiv(imagesx($page), 2), intdiv(imagesy($page), 2)))['red'])->toBeGreaterThan(240);
});
