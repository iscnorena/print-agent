<?php

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['whatsapp.abandon_hours' => 12, 'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.api_version' => 'v25.0']);
    Storage::fake(config('printing.disk'));
    Http::fake(['*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);
});

it('cancels orders nobody answered and deletes their files', function () {
    $stale = Order::factory()->create(['status' => OrderStatus::Quoting]);
    $stale->business->update(['whatsapp_phone_number_id' => '100200300']);
    Storage::disk(config('printing.disk'))->put("orders/{$stale->id}/tarea.pdf", '%PDF-');
    WhatsAppMessage::create([
        'business_id' => $stale->business_id, 'customer_id' => $stale->customer_id, 'wa_message_id' => 'wamid.in',
        'direction' => 'in', 'type' => 'text', 'status' => 'processed',
    ]);
    $stale->forceFill(['updated_at' => now()->subHours(13)])->saveQuietly();

    $recent = Order::factory()->create(['status' => OrderStatus::Collecting]);
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed]);
    $confirmed->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();

    $this->artisan('orders:expire-abandoned')->expectsOutput('1 abandoned order(s) expired.')->assertSuccessful();

    expect($stale->fresh()->status)->toBe(OrderStatus::Expired)
        ->and($recent->fresh()->status)->toBe(OrderStatus::Collecting)
        ->and($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and(Storage::disk(config('printing.disk'))->allFiles("orders/{$stale->id}"))->toBe([]);

    Http::assertSent(fn (Request $request) => ($request['text']['body'] ?? null) === 'Cancelé tu pedido porque no recibí respuesta. Si todavía lo necesitas, mándame tus archivos otra vez.');
});
