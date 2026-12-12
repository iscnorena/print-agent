<?php

use App\Exceptions\MediaRejected;
use App\Services\Documents\PdfTools;

beforeEach(function () {
    $this->tools = app(PdfTools::class);
    $this->path = tempnam(sys_get_temp_dir(), 'pdf-test-');
});

afterEach(fn () => @unlink($this->path));

it('counts the pages of a PDF', function () {
    file_put_contents($this->path, pdfWithColor([0, 0.5, 1]));

    expect($this->tools->pageCount($this->path))->toBe(3);
});

it('measures how much of each page is in color', function () {
    file_put_contents($this->path, pdfWithColor([0, 0.25, 0.5, 1]));

    $areas = $this->tools->colorAreas($this->path);

    expect($areas)->toHaveCount(4)
        ->and($areas[0])->toBeLessThan(0.002)
        ->and($areas[1])->toEqualWithDelta(0.25, 0.03)
        ->and($areas[2])->toEqualWithDelta(0.5, 0.03)
        ->and($areas[3])->toBeGreaterThan(0.97);
});

it('treats black text and gray as no color', function () {
    file_put_contents($this->path, file_get_contents(base_path('tests/Fixtures/one-page.pdf')));

    expect($this->tools->colorAreas($this->path)[0])->toBeLessThan(0.002);
});

it('rejects a damaged PDF', function () {
    file_put_contents($this->path, "%PDF-1.7\nnot really a pdf");

    $this->tools->pageCount($this->path);
})->throws(MediaRejected::class, 'parece dañado');

it('renders a page as JPEG, in gray when asked', function () {
    file_put_contents($this->path, pdfWithColor([1]));

    $color = imagecreatefromstring($this->tools->renderPage($this->path, 1, 20));
    $gray = imagecreatefromstring($this->tools->renderPage($this->path, 1, 20, grayscale: true));

    $pixel = fn ($image) => imagecolorsforindex($image, imagecolorat($image, 10, 10));
    expect($pixel($color)['red'])->toBeGreaterThan($pixel($color)['green'] + 100)
        ->and($pixel($gray)['red'])->toBe($pixel($gray)['green'])
        ->and($pixel($gray)['green'])->toBe($pixel($gray)['blue']);
});

/**
 * A raw PPM image, one pixel per [r, g, b].
 *
 * @param  list<array{int, int, int}>  $pixels
 */
function ppm(array $pixels): string
{
    return 'P6 '.count($pixels)." 1 255\n".implode('', array_map(fn (array $rgb): string => implode('', array_map(chr(...), $rgb)), $pixels));
}

it('tells soft color on white paper from the tint of a scan', function (array $parts, float $share) {
    $pixels = [];
    foreach ($parts as [$count, $rgb]) {
        array_push($pixels, ...array_fill(0, $count, $rgb));
    }

    expect(PdfTools::colorShare(ppm($pixels)))->toBe($share);
})->with([
    // Birth certificate: muted green frame and seal, black text, white paper.
    'certificate' => [[[700, [255, 255, 255]], [100, [20, 20, 20]], [200, [176, 200, 182]]], 0.2],
    'gray certificate' => [[[700, [255, 255, 255]], [100, [20, 20, 20]], [200, [185, 188, 186]]], 0.0],
    'a soft dot is not enough' => [[[980, [255, 255, 255]], [20, [176, 200, 182]]], 0.0],
    // Black text on yellowish paper, with a shadow: the whole sheet has the same tint.
    'yellowish scan' => [[[700, [236, 228, 204]], [200, [200, 193, 173]], [100, [40, 38, 34]]], 0.0],
    'soft color on a yellowish scan' => [[[800, [236, 228, 204]], [100, [40, 38, 34]], [100, [170, 200, 200]]], 0.1],
]);

it('measures how much of a page takes ink, once it has color', function (array $pixels, float $share) {
    expect(PdfTools::colorShare(ppm($pixels)))->toBe($share);
})->with([
    // A photo: its red, its gray and its shadow all take ink; only bare paper does not.
    'photo' => [[[255, 0, 0], [128, 128, 128], [20, 20, 20], [255, 255, 255]], 0.75],
    // Black text with no color is a black and white page, however much ink it has.
    'black text' => [[[0, 0, 0], [0, 0, 0], [255, 255, 255], [255, 255, 255]], 0.0],
    'light gray paper is paper' => [[[255, 0, 0], [240, 240, 240]], 0.5],
]);
