<?php

use App\Enums\PageClass;
use App\Services\Orders\OrderQuote;
use App\Services\Orders\OrderSubmission;
use App\Services\Orders\QuoteLine;
use Tests\TestCase;

uses(TestCase::class);

it('classifies a page by how much of it is in color', function (float $area, bool $colorOrder, PageClass $class) {
    expect(PageClass::of($area, $colorOrder))->toBe($class);
})->with([
    'black and white order' => [0.9, false, PageClass::Gray],
    'no color in a color order' => [0.0, true, PageClass::Gray],
    'a speck of color' => [0.001, true, PageClass::Gray],
    'a logo' => [0.05, true, PageClass::ColorHalf],
    'exactly half' => [0.5, true, PageClass::ColorHalf],
    'more than half' => [0.51, true, PageClass::ColorFull],
]);

it('writes page lists as ranges the agent understands', function (array $pages, string $range) {
    expect(OrderSubmission::ranges($pages))->toBe($range);
})->with([
    [[1], '1'],
    [[1, 2, 3], '1-3'],
    [[1, 2, 3, 5], '1-3,5'],
    [[2, 4, 5, 6, 9], '2,4-6,9'],
]);

it('shows pesos without decimals when whole', function () {
    expect(OrderQuote::money(24))->toBe('$24')
        ->and(OrderQuote::money(24.5))->toBe('$24.50')
        ->and(OrderQuote::money(1250))->toBe('$1,250');
});

it('describes a line by its kinds of pages', function (array $counts, string $text) {
    expect((new QuoteLine('tarea.pdf', array_sum($counts), $counts, 0))->describe())->toBe($text);
})->with([
    'black and white' => [['gray' => 3], 'tarea.pdf · 3 págs.'],
    'one page' => [['gray' => 1], 'tarea.pdf · 1 pág.'],
    'all color' => [['color_full' => 2], 'tarea.pdf · 2 págs. (2 color)'],
    'mixed' => [['color_full' => 1, 'color_half' => 1, 'gray' => 1], 'tarea.pdf · 3 págs. (1 color, 1 media hoja color, 1 sin color)'],
]);
