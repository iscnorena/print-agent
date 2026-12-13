<?php

use App\Services\Raffles\RaffleList;

it('splits the numbers into sheets', function (int $numbers, array $sheets) {
    expect((new RaffleList('Canasta', null, null, $numbers))->sheets())->toBe($sheets);
})->with([
    [10, [10]],
    [30, [30]],
    [40, [40]],
    [50, [50]],
    [60, [30, 30]],
    [75, [38, 37]],
    [100, [50, 50]],
    [150, [30, 30, 30, 30, 30]],
    [200, [50, 50, 50, 50]],
    [300, [50, 50, 50, 50, 50, 50]],
    [101, [34, 34, 33]],
]);

it('writes the title and the price', function () {
    expect((new RaffleList('Canasta', 'Ana', 50.0, 30)))->title()->toBe('Rifa con causa "Canasta"')->priceText()->toBe('Costo del boleto $50 pesos')
        ->and((new RaffleList('Canasta', null, 12.5, 30)))->title()->toBe('Rifa "Canasta"')->priceText()->toBe('Costo del boleto $12.50 pesos');
});
