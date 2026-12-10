<?php

use App\Services\Images\ImageChoice;
use App\Services\Images\ImageChoiceSheet;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function wikiChoice(string $file): ImageChoice
{
    return new ImageChoice(key: 'w'.crc32($file), tags: $file, hit: ['thumb' => "https://upload.wikimedia.org/wikipedia/commons/{$file}"]);
}

function jpegBytes(): string
{
    $image = imagecreatetruecolor(40, 30);
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

it('keeps the sheet when one thumbnail does not download', function () {
    Sleep::fake();
    Http::fake([
        'upload.wikimedia.org/wikipedia/commons/bad.jpg' => Http::response('busy', 500),
        'upload.wikimedia.org/*' => Http::response(jpegBytes()),
    ]);

    $sheet = app(ImageChoiceSheet::class)->render([wikiChoice('good.jpg'), wikiChoice('bad.jpg'), wikiChoice('other.jpg')]);

    expect(imagecreatefromstring($sheet))->toBeInstanceOf(GdImage::class);
});

it('asks Wikimedia again after a 429', function () {
    Sleep::fake();
    Http::fakeSequence('upload.wikimedia.org/*')
        ->push('slow down', 429)
        ->push(jpegBytes());

    $sheet = app(ImageChoiceSheet::class)->render([wikiChoice('busy.jpg')]);

    expect(imagecreatefromstring($sheet))->toBeInstanceOf(GdImage::class);
    Http::assertSentCount(2);
});
