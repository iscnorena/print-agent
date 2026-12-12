<?php

use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Enums\QrSource;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\QrArrival;
use App\Models\QrScan;
use App\Models\User;
use App\Services\SalesReport;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const PHONE_BROWSER = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Chrome/140 Mobile Safari/537.36'];

beforeEach(function () {
    $this->business = onBusiness(Business::factory()->create(['name' => 'Gabbana', 'bot_whatsapp' => '7411370495']));
});

it('counts the scan and opens the chat with where the code was', function () {
    $this->get('/q/s', PHONE_BROWSER)
        ->assertRedirect('https://wa.me/527411370495?text=Hola%2C%20vi%20su%20c%C3%B3digo%20en%20una%20sopa%20de%20letras');

    expect(QrScan::sole())->source->toBe(QrSource::WordSearch)->business_id->toBe($this->business->id);
});

it('does not count link previews and search engines', function () {
    foreach (['WhatsApp/2.24', 'facebookexternalhit/1.1', 'Googlebot/2.1'] as $agent) {
        $this->get('/q/m', ['User-Agent' => $agent])->assertRedirect();
    }
    $this->head('/q/m', PHONE_BROWSER)->assertRedirect();

    expect(QrScan::count())->toBe(0);
});

it('goes to the upload page when the code or the bot is unknown', function () {
    $this->get('/q/z', PHONE_BROWSER)->assertRedirect(route('customer.uploads.create'));
    $this->business->update(['bot_whatsapp' => null]);
    $this->get('/q/m', PHONE_BROWSER)->assertRedirect(route('customer.uploads.create'));

    expect(QrScan::count())->toBe(0);
});

it('has a short link of its own for every place', function () {
    $codes = array_map(fn (QrSource $source): string => $source->code(), QrSource::cases());

    expect(array_unique($codes))->toHaveCount(count(QrSource::cases()));
    foreach (QrSource::cases() as $source) {
        expect(QrSource::fromCode($source->code()))->toBe($source)
            ->and(QrSource::inMessage($source->message()))->toBe([$source, '']);
    }
});

it('reads where the customer came from in their message', function (string $text, ?array $found) {
    expect(QrSource::inMessage($text))->toBe($found);
})->with([
    ['hola vi su codigo en una monografia', [QrSource::Monograph, '']],
    ['Hola, vi su código en el mostrador, quiero imprimir', [QrSource::Counter, 'quiero imprimir']],
    ['Quiero una sopa de letras de animales', null],
    ['Hola', null],
]);

it('makes the counter poster, ready to print', function () {
    $operator = User::factory()->create(['business_id' => $this->business->id]);

    $this->actingAs($operator)->get(route('operator.print-jobs.index'))->assertSee('Cartel de WhatsApp');
    $this->actingAs($operator)->post(route('operator.print-jobs.poster'))->assertRedirect();

    $path = glob(storage_path("app/pdf-tools/{$this->business->id}/*/file.pdf"))[0];
    $text = Process::run(['pdftotext', $path, '-'])->output();
    File::deleteDirectory(storage_path('app/pdf-tools'));
    expect($text)->toContain('Imprime desde')->toContain('741 137 0495')->toContain('Gabbana');
});

it('reports what each code brought in', function () {
    $location = Location::factory()->create(['business_id' => $this->business->id]);
    $order = function (Customer $customer, int $daysAgo, float $total) use ($location): void {
        $order = Order::factory()->create(['location_id' => $location->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Confirmed, 'total' => $total]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        PrintJob::factory()->create(['location_id' => $location->id, 'customer_id' => $customer->id, 'order_id' => $order->id, 'status' => PrintJobStatus::Printed, 'queued_at' => now()]);
    };
    $arrive = function (Customer $customer, QrSource $source, int $daysAgo, bool $new): void {
        QrArrival::record($this->business, $customer, $source, $new);
        QrArrival::latest('id')->first()->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    };
    $ana = Customer::factory()->create(['business_id' => $this->business->id]);
    $luis = Customer::factory()->create(['business_id' => $this->business->id]);

    QrScan::create(['business_id' => $this->business->id, 'source' => QrSource::Counter]);
    QrScan::create(['business_id' => $this->business->id, 'source' => QrSource::Counter]);
    QrScan::create(['business_id' => Business::factory()->create()->id, 'source' => QrSource::Counter]);
    $arrive($ana, QrSource::Counter, 2, true);
    $arrive($ana, QrSource::Counter, 2, false);
    $arrive($luis, QrSource::WordSearch, 20, true);
    $order($ana, 1, 12);   // The day after arriving.
    $order($ana, 3, 50);   // Before arriving.
    $order($luis, 0, 30);  // Too long after.

    $report = app(SalesReport::class)->for($this->business, now()->subDays(5)->toImmutable(), now()->addMinute()->toImmutable());

    expect($report['qr'][0])->toBe(['source' => QrSource::Counter, 'scans' => 2, 'wrote' => 1, 'new' => 1, 'orders' => 1, 'charged' => 12.0])
        ->and($report['qr'][1])->toBe(['source' => QrSource::WordSearch, 'scans' => 0, 'wrote' => 0, 'new' => 0, 'orders' => 0, 'charged' => 0.0]);

    $this->actingAs(User::factory()->create(['business_id' => $this->business->id]))
        ->get(route('operator.print-jobs.reports', ['period' => 'month']))
        ->assertOk()
        ->assertSeeInOrder(['Quién llega por los códigos QR', 'Cartel del mostrador', 'Sopas de letras']);
});
