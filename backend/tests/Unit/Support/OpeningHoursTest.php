<?php

use App\Support\OpeningHours;
use Carbon\CarbonImmutable;

$gabbana = fn (): OpeningHours => OpeningHours::from([
    'mon' => ['09:00', '18:00'], 'tue' => ['09:00', '18:00'], 'wed' => ['09:00', '18:00'], 'thu' => ['09:00', '18:00'],
    'fri' => ['09:00', '18:00'], 'sat' => ['09:00', '14:00'], 'sun' => ['09:00', '16:00'],
]);

it('writes the hours as people say them', function () use ($gabbana) {
    expect($gabbana()->text())->toBe('lunes a viernes de 9 am a 6 pm, sábado de 9 am a 2 pm y domingo de 9 am a 4 pm')
        ->and(OpeningHours::everyDay('08:30', '20:00')->text())->toBe('lunes a domingo de 8:30 am a 8 pm')
        ->and(OpeningHours::from(['sat' => ['10:00', '13:00'], 'sun' => ['10:00', '13:00']])->text())->toBe('lunes a viernes cerrado y sábado y domingo de 10 am a 1 pm')
        ->and(OpeningHours::time('12:00'))->toBe('12 pm');
});

it('knows when it opens next', function (string $now, string $opening, string $said) use ($gabbana) {
    $at = CarbonImmutable::parse($now);
    $next = $gabbana()->nextOpening($at);

    expect($next->format('Y-m-d H:i'))->toBe($opening)
        ->and(OpeningHours::when($next, $at))->toBe($said);
})->with([
    'before opening' => ['2026-12-09 07:45', '2026-12-09 09:00', 'hoy a las 9 am'],
    'after closing' => ['2026-12-09 19:00', '2026-12-10 09:00', 'mañana a las 9 am'],
    'saturday afternoon' => ['2026-12-12 15:00', '2026-12-13 09:00', 'mañana a las 9 am'],
]);

it('says "a la 1" for one o\'clock and names the day further away', function () {
    $hours = OpeningHours::from(['mon' => ['13:00', '18:00']]);
    $at = CarbonImmutable::parse('2026-12-10 10:00'); // Thursday.

    expect(OpeningHours::when($hours->nextOpening($at), $at))->toBe('el lunes a la 1 pm');
});
