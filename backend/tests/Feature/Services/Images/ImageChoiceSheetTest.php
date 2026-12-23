<?php

use App\Exceptions\MediaRejected;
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

it('says so when the picture does not download', function () {
    Sleep::fake();
    Http::fake([
        'upload.wikimedia.org/*' => Http::response('busy', 500),
    ]);

    app(ImageChoiceSheet::class)->render(wikiChoice('bad.jpg'), 1);
})->throws(MediaRejected::class);

it('asks Wikimedia again after a 429', function () {
    Sleep::fake();
    Http::fakeSequence('upload.wikimedia.org/*')
        ->push('slow down', 429)
        ->push(jpegBytes());

    $sheet = app(ImageChoiceSheet::class)->render(wikiChoice('busy.jpg'), 12);

    expect(imagecreatefromstring($sheet))->toBeInstanceOf(GdImage::class);
    Http::assertSentCount(2);
});
