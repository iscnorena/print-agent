<?php

use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Jobs\NotifyOrderPrinted;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\WhatsAppMessage;
use App\Services\PrintJobService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.api_version' => 'v25.0']);
    Http::fake(['*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);

    $business = Business::factory()->create(['name' => 'Papelería Gabbana', 'whatsapp_phone_number_id' => '100200300']);
    $location = Location::factory()->create(['business_id' => $business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $location->id]);
    $this->customer = Customer::factory()->create(['business_id' => $business->id, 'phone' => '7441234567']);
    $this->order = Order::factory()->create([
        'business_id' => $business->id, 'location_id' => $location->id, 'customer_id' => $this->customer->id,
        'status' => OrderStatus::Confirmed, 'folio' => '12-4567',
    ]);
    $this->jobs = PrintJob::factory()->count(2)->queuedOn($this->printer)->create(['order_id' => $this->order->id, 'location_id' => $location->id]);

    $this->lastMessage = WhatsAppMessage::create([
        'business_id' => $business->id, 'customer_id' => $this->customer->id, 'wa_message_id' => 'wamid.in',
        'direction' => 'in', 'type' => 'text', 'status' => 'processed',
    ]);
});

function printAll(iterable $jobs): void
{
    $service = app(PrintJobService::class);
    foreach ($jobs as $job) {
        $service->transition($job, PrintJobStatus::Printing);
        $service->transition($job, PrintJobStatus::Printed);
    }
}

function readyTexts(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => ($r['type'] ?? null) === 'text')->map(fn (Request $r) => $r['text']['body'])->values()->all();
}

it('tells the customer once the whole order is printed', function () {
    printAll([$this->jobs[0]]);
    expect(readyTexts())->toBe([]);

    printAll([$this->jobs[1]]);
    expect(readyTexts())->toBe(['Tu impresión 12-4567 ya está lista. Pasa por ella a Papelería Gabbana.']);
});

it('tells only once', function () {
    printAll($this->jobs);
    dispatch_sync(new NotifyOrderPrinted($this->order->id));

    expect(readyTexts())->toHaveCount(1);
});

it('stays quiet outside WhatsApp\'s 24-hour window', function () {
    $this->lastMessage->forceFill(['created_at' => now()->subDays(2)])->save();

    printAll($this->jobs);

    expect(readyTexts())->toBe([]);
});
