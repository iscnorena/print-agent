<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config([
        'whatsapp.remind_after_hours' => 22, 'whatsapp.abandon_after_hours' => 24, 'whatsapp.purge_after_hours' => 72,
        'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.api_version' => 'v25.0',
    ]);
    Storage::fake(config('printing.disk'));
    Http::fake(['*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);

    $business = Business::factory()->create(['whatsapp_phone_number_id' => '100200300']);
    $location = Location::factory()->create(['business_id' => $business->id]);
    $customer = Customer::factory()->create(['business_id' => $business->id, 'phone' => '7441234567']);
    $this->order = Order::factory()->create([
        'business_id' => $business->id, 'location_id' => $location->id, 'customer_id' => $customer->id,
        'status' => OrderStatus::Quoting, 'step' => OrderStep::Copies, 'color' => false,
    ]);
    $this->order->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => 'tarea.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1, 'path' => $this->order->storageDir().'/tarea.pdf', 'pages' => 1, 'page_color_areas' => [0.0]]);
    Storage::disk(config('printing.disk'))->put($this->order->storageDir().'/tarea.pdf', '%PDF-');
});

function silentFor(Order $order, int $hours, int $extraMinutes = 1): void
{
    $order->update(['last_message_at' => now()->subHours($hours)->subMinutes($extraMinutes)]);
}

function followUp(): void
{
    test()->artisan('orders:follow-up')->assertSuccessful();
}

function texts(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => isset($r['type']))
        ->map(fn (Request $r) => $r['text']['body'] ?? $r['interactive']['body']['text'])->values()->all();
}

it('leaves recent orders alone', function () {
    silentFor($this->order, 21);

    followUp();

    expect(texts())->toBe([])->and($this->order->fresh()->reminded_at)->toBeNull();
});

it('reminds before WhatsApp\'s window closes and repeats the pending question', function () {
    silentFor($this->order, 22);

    followUp();
    followUp();

    expect(texts())->toBe([
        'Hola, ¿sigues ahí? Tu pedido está esperando tu respuesta. Si no me contestas en las próximas 2 horas, lo daré de baja.',
        '¿Cuántas copias quieres?',
    ])->and($this->order->fresh())
        ->reminded_at->not->toBeNull()
        ->status->toBe(OrderStatus::Quoting);
});

it('reminds again after a new silence', function () {
    silentFor($this->order, 22);
    followUp();

    // The customer answered an hour later (window reopened) and went quiet again.
    $this->travel(23)->hours();
    silentFor($this->order, 22);
    followUp();

    expect(texts())->toHaveCount(4);
});

it('marks the order abandoned when the window closes, keeping the files', function () {
    silentFor($this->order, 24);

    followUp();

    expect($this->order->fresh())
        ->status->toBe(OrderStatus::Abandoned)
        ->abandoned_at->not->toBeNull()
        ->and(texts())->toBe([]);
    Storage::disk(config('printing.disk'))->assertExists($this->order->storageDir().'/tarea.pdf');
});

it('deletes the files after 72 hours', function () {
    silentFor($this->order, 72);
    $this->order->update(['status' => OrderStatus::Abandoned, 'abandoned_at' => now()->subDays(2)]);

    followUp();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Expired)
        ->and(Storage::disk(config('printing.disk'))->allFiles($this->order->storageDir()))->toBe([]);
});

it('never touches confirmed orders', function () {
    $this->order->update(['status' => OrderStatus::Confirmed]);
    silentFor($this->order, 100);

    followUp();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Confirmed)->and(texts())->toBe([]);
});
