<?php

use App\Models\Order;
use App\Services\Documents\ImageSheetComposer;
use App\Services\Documents\ShopLegend;
use App\Services\Orders\OrderPreview;
use App\Services\Orders\OrderPricer;
use App\Services\Orders\Printable;
use Illuminate\Support\Facades\Storage;

it('shows each sheet with its own shape', function (array $photos, int $width, int $height) {
    $disk = Storage::fake(config('printing.disk'));
    $printables = [];
    foreach ($photos as $i => [$photoWidth, $photoHeight]) {
        $disk->put("{$i}.jpg", photoJpeg(20, 90, 200, $photoWidth, $photoHeight));
        $disk->put("{$i}.pdf", app(ImageSheetComposer::class)->compose([$disk->path("{$i}.jpg")], 1, new ShopLegend('Papelería X', '7201369593', 'https://example.test/x')));
        $printables[] = new Printable('foto', "{$i}.pdf", [0.9]);
    }
    $pricer = Mockery::mock(OrderPricer::class);
    $pricer->shouldReceive('printables')->andReturn($printables);

    $preview = imagecreatefromstring(app(OrderPreview::class)->render(Order::factory()->create(['color' => true]), $pricer));

    expect([imagesx($preview), imagesy($preview)])->toBe([$width, $height]);
})->with([
    'portrait' => [[[900, 1200]], 332, 420],
    'landscape' => [[[1200, 900]], 420, 332],
    'both' => [[[900, 1200], [1200, 900]], 648, 420],
]);
