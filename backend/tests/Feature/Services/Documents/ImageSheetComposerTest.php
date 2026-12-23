<?php

use App\Services\Documents\ImageSheetComposer;
use App\Services\Documents\PdfTools;
use App\Services\Documents\ShopLegend;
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

it('makes the sheet landscape when its photos are, so the legend goes below them', function (int $width, int $height, int $perSheet, bool $legend, bool $landscape) {
    $pdf = app(ImageSheetComposer::class)->compose(photoFiles($this->dir, $perSheet, photoJpeg(20, 90, 200, $width, $height)), $perSheet, $legend ? new ShopLegend('Papelería X', '7201369593', 'https://example.test/x') : null);

    // FPDF writes a page's own size only when it is not the document's (portrait).
    expect(str_contains($pdf, '/MediaBox [0 0 792.00 612.00]'))->toBe($landscape)
        ->and(substr_count($pdf, '/Type /Page'."\n"))->toBe(1);
})->with([
    'landscape' => [1600, 1200, 1, true, true],
    'portrait' => [1200, 1600, 1, true, false],
    'almost square' => [900, 822, 1, true, false],
    'without legend' => [1600, 1200, 1, false, false],
    'two portrait ones' => [1200, 1600, 2, true, true],
    'two landscape ones' => [1600, 1200, 2, true, false],
]);
