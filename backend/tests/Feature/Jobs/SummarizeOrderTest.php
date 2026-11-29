<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Jobs\SummarizeOrder;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['whatsapp.collect_seconds' => 15, 'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.api_version' => 'v25.0']);
    Http::fake(['*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);

    $business = Business::factory()->create(['whatsapp_phone_number_id' => '100200300']);
    $location = Location::factory()->create(['business_id' => $business->id]);
    $customer = Customer::factory()->create(['business_id' => $business->id, 'phone' => '7441234567']);

    $this->order = Order::factory()->create([
        'location_id' => $location->id,
        'business_id' => $business->id,
        'customer_id' => $customer->id,
        'last_file_at' => now()->subSeconds(20),
    ]);
    $this->order->files()->createMany([
        ['kind' => OrderFileKind::Pdf, 'original_name' => 'tarea.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'path' => 'x.pdf'],
        ...array_fill(0, 3, ['kind' => OrderFileKind::Image, 'mime' => 'image/jpeg', 'size_bytes' => 10, 'path' => 'x.jpg']),
    ]);
});

it('answers once the files stop arriving, listing them', function () {
    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertSent(fn (Request $request) => $request['to'] === '527441234567'
        && $request['text']['body'] === "Recibí 4 archivos para un solo pedido:\n• tarea.pdf\n• 3 fotos\n\nSi te falta alguno, mándamelo ahora y lo agrego al mismo pedido.");
    expect($this->order->fresh()->summarized_at)->not->toBeNull();
});

it('lets the run of a newer file answer instead', function () {
    $this->order->update(['last_file_at' => now()->subSeconds(3)]);

    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertNothingSent();
});

it('answers only once for the same files', function () {
    SummarizeOrder::dispatchSync($this->order->id);
    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertSentCount(1);
});

it('answers again when more files arrive after the summary', function () {
    SummarizeOrder::dispatchSync($this->order->id);
    $this->travel(30)->seconds();
    $this->order->update(['last_file_at' => now()->subSeconds(16)]);

    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertSentCount(2);
});

it('does nothing for an order that is no longer collecting', function () {
    $this->order->update(['status' => OrderStatus::Cancelled]);

    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertNothingSent();
});

it('speaks in singular for one file', function () {
    $this->order->files()->where('kind', OrderFileKind::Image)->delete();

    expect(SummarizeOrder::message($this->order->fresh()))->toStartWith("Recibí tu archivo:\n• tarea.pdf");
});
