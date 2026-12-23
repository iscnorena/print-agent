<?php

use App\Services\Documents\ImageSheetComposer;

it('puts the copies on the sheets, filling the last one only with the same photo', function (array $photos, int $perSheet, int $copies, array $placed) {
    expect(ImageSheetComposer::layout($photos, $perSheet, $copies))->toBe($placed);
})->with([
    '10 invitations, 4 per sheet' => [['inv'], 4, 10, array_fill(0, 12, 'inv')],
    '3 different photos keep the empty space' => [['a', 'b', 'c'], 4, 1, ['a', 'b', 'c']],
    '2 photos twice, 4 per sheet' => [['a', 'b'], 4, 2, ['a', 'a', 'b', 'b']],
    '3 photos twice, 4 per sheet' => [['a', 'b', 'c'], 4, 2, ['a', 'a', 'b', 'b', 'c', 'c']],
    'one photo once fills its sheet' => [['inv'], 4, 1, ['inv', 'inv', 'inv', 'inv']],
    'whole sheet: the printer makes the copies' => [['a', 'b'], 1, 5, ['a', 'b']],
]);

it('names the sheets by what is on them', function () {
    expect(ImageSheetComposer::label('invitacion.jpg', 1, 4, 10))->toBe('invitacion.jpg × 10, 4 por hoja')
        ->and(ImageSheetComposer::label('1 foto', 3, 4, 1))->toBe('3 fotos, 4 por hoja')
        ->and(ImageSheetComposer::label('1 foto', 1, 1, 3))->toBe('1 foto');
});

it('turns a photo only when it comes out clearly bigger', function (int $width, int $height, int $perSheet, bool $turned) {
    expect(ImageSheetComposer::turns($width, $height, ...ImageSheetComposer::cellSize($perSheet)))->toBe($turned);
})->with([
    'almost square, wide' => [900, 822, 1, false],
    'square' => [1000, 1000, 1, false],
    'landscape 4:3' => [1600, 1200, 1, true],
    'landscape 5:4' => [1250, 1000, 1, true],
    'portrait' => [1200, 1600, 1, false],
    'portrait on wide spaces' => [1200, 1600, 2, true],
    'almost square on wide spaces' => [822, 900, 2, false],
]);
