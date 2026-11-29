<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Jobs\SummarizeOrder;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Services\Bot\OrderConversation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['whatsapp.collect_seconds' => 15, 'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.api_version' => 'v25.0']);
    Storage::fake(config('printing.disk'));
    Http::fake(['*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);

    $business = Business::factory()->create(['whatsapp_phone_number_id' => '100200300']);
    $location = Location::factory()->create(['business_id' => $business->id]);
    Printer::factory()->create(['location_id' => $location->id, 'supports_color' => true]);
    $customer = Customer::factory()->create(['business_id' => $business->id, 'phone' => '7441234567']);

    $this->order = Order::factory()->create([
        'location_id' => $location->id,
        'business_id' => $business->id,
        'customer_id' => $customer->id,
        'last_file_at' => now()->subSeconds(20),
    ]);
    $this->order->files()->createMany([
        ['kind' => OrderFileKind::Pdf, 'original_name' => 'tarea.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'path' => 'x.pdf', 'pages' => 1, 'page_color_areas' => [0.0]],
        ...array_fill(0, 3, ['kind' => OrderFileKind::Image, 'mime' => 'image/jpeg', 'size_bytes' => 10, 'path' => 'x.jpg', 'pages' => 1]),
    ]);
});

/**
 * @return list<Request>
 */
function botRequests(): array
{
    return Http::recorded()->map(fn (array $pair): Request => $pair[0])->filter(fn (Request $request): bool => isset($request['type']))->values()->all();
}

it('answers once the files stop arriving and asks the first question', function () {
    SummarizeOrder::dispatchSync($this->order->id);

    [$received, $question] = botRequests();
    expect($received['to'])->toBe('527441234567')
        ->and($received['text']['body'])->toBe("Recibí 4 archivos para un solo pedido:\n• tarea.pdf\n• 3 fotos")
        ->and($question['interactive']['body']['text'])->toBe('¿Cuántas fotos quieres por hoja?')
        ->and($this->order->fresh())
        ->status->toBe(OrderStatus::Quoting)
        ->step->toBe(OrderStep::ImagesPerSheet)
        ->summarized_at->not->toBeNull();
});

it('lets the run of a newer file answer instead', function () {
    $this->order->update(['last_file_at' => now()->subSeconds(3)]);

    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertNothingSent();
});

it('answers only once for the same files', function () {
    SummarizeOrder::dispatchSync($this->order->id);
    SummarizeOrder::dispatchSync($this->order->id);

    expect(botRequests())->toHaveCount(2);
});

it('keeps earlier answers when more files arrive', function () {
    $this->order->files()->where('kind', OrderFileKind::Image)->delete();
    $this->order->update(['color' => false, 'copies' => 1, 'summarized_at' => now()->subMinute()]);

    SummarizeOrder::dispatchSync($this->order->id);

    expect($this->order->fresh()->step)->toBe(OrderStep::Review);
});

it('does nothing for an order that is no longer collecting', function () {
    $this->order->update(['status' => OrderStatus::Cancelled]);

    SummarizeOrder::dispatchSync($this->order->id);

    Http::assertNothingSent();
});

it('speaks in singular for one file', function () {
    $this->order->files()->where('kind', OrderFileKind::Image)->delete();

    expect(OrderConversation::filesReceived($this->order->fresh()))->toBe("Recibí tu archivo:\n• tarea.pdf");
});
