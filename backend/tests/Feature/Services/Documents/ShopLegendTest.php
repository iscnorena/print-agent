<?php

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\QrSource;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Services\Documents\ShopLegend;
use App\Services\Orders\OrderPricer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

function legendText(Business $business): string
{
    $pdf = new FPDF('P', 'mm', 'Letter');
    $pdf->AddPage();
    ShopLegend::for($business, QrSource::WordSearch)->draw($pdf);
    $path = tempnam(sys_get_temp_dir(), 'legend-');
    file_put_contents($path, $pdf->Output('S'));
    $text = Process::run(['pdftotext', $path, '-'])->output();
    unlink($path);

    return $text;
}

it('names the shop, and the bot when its number is known', function () {
    expect(legendText(new Business(['name' => 'Papelería Gabbana', 'bot_whatsapp' => '7411370495'])))
        ->toContain('Hecho en Papelería Gabbana')
        ->toContain('Pide la tuya por WhatsApp: 741 137 0495')
        ->and(legendText(new Business(['name' => 'Papelería Gabbana'])))
        ->toContain('Hecho en Papelería Gabbana')
        ->not->toContain('WhatsApp');
});

it('goes on sheets of searched images, never with the customer\'s own photos', function (array $fromSearch, bool $legend) {
    Storage::fake(config('printing.disk'));
    $disk = Storage::disk(config('printing.disk'));
    $business = Business::factory()->create(['name' => 'Gabbana']);
    $order = Order::create([
        'business_id' => $business->id,
        'location_id' => Location::factory()->create(['business_id' => $business->id])->id,
        'customer_id' => Customer::factory()->create(['business_id' => $business->id])->id,
        'channel' => Channel::WhatsApp, 'status' => OrderStatus::Collecting, 'images_per_sheet' => 2, 'copies' => 1,
    ]);
    foreach ($fromSearch as $i => $searched) {
        $disk->put("photo-{$i}.jpg", UploadedFile::fake()->image('a.jpg', 300, 400)->getContent());
        $order->files()->create(['kind' => OrderFileKind::Image, 'from_image_search' => $searched, 'mime' => 'image/jpeg', 'size_bytes' => 1, 'path' => "photo-{$i}.jpg", 'width' => 300, 'height' => 400]);
    }

    app(OrderPricer::class)->prepareImages($order->fresh());

    $text = Process::run(['pdftotext', $disk->path($order->fresh()->images_pdf_path), '-'])->output();
    expect(str_contains($text, 'Hecho en Gabbana'))->toBe($legend);
})->with([
    'all searched' => [[true, true], true],
    'all the customer\'s' => [[false, false], false],
    'mixed' => [[true, false], false],
]);
