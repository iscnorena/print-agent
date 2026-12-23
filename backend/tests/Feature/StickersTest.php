<?php

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\PrintJobStatus;
use App\Enums\Sticker;
use App\Enums\TranslationStatus;
use App\Jobs\NotifyOrderPrinted;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\LogoOrder;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Translation;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Bot\OrderConversation;
use App\Services\Bot\Stickers;
use App\Services\Logos\LogoDesk;
use App\Services\Translations\TranslationDesk;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| The stickers the bot adds after some messages, for the shops that chose a set.
*/

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();
    config(['whatsapp.token' => 'token', 'whatsapp.base_url' => 'https://graph.facebook.com', 'services.telegram.token' => null]);
    $this->media = fn () => Http::response(['id' => 'media-1']);
    Http::fake([
        '*/media' => fn () => ($this->media)(),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);
    $this->shop = Business::factory()->create(['subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'sticker_set' => 'gabbana', 'offers_translation' => true, 'offers_logo' => true]);
    $this->location = Location::factory()->create(['business_id' => $this->shop->id]);
    $this->customer = Customer::factory()->create(['business_id' => $this->shop->id, 'phone' => '7441234567', 'wa_id' => '5217441234567']);
    WhatsAppMessage::create(['business_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'wa_message_id' => 'wamid.in', 'direction' => 'in', 'type' => 'text', 'status' => 'processed']);
});

/** What went out, in order: "text", "sticker", "upload". */
function sentKinds(): array
{
    return Http::recorded()->map(fn (array $pair): Request => $pair[0])
        ->map(fn (Request $request): ?string => str_ends_with($request->url(), '/media') ? 'upload' : ($request['type'] ?? null))->filter()->values()->all();
}

function sentStickers(): array
{
    return WhatsAppMessage::query()->where('type', 'sticker')->pluck('body')->all();
}

function printedOrder(): Order
{
    $printer = Printer::factory()->create(['location_id' => test()->location->id]);
    $order = Order::factory()->create(['business_id' => test()->shop->id, 'location_id' => test()->location->id, 'customer_id' => test()->customer->id, 'status' => OrderStatus::Confirmed, 'folio' => fake()->unique()->numerify('##-####')]);
    PrintJob::factory()->queuedOn($printer)->create(['order_id' => $order->id, 'location_id' => test()->location->id, 'status' => PrintJobStatus::Printed]);

    return $order;
}

it('has every sticker of every set, as WhatsApp asks for them', function (string $set): void {
    foreach (Sticker::cases() as $sticker) {
        $file = resource_path("stickers/{$set}/{$sticker->value}.webp");
        expect($file)->toBeFile()->and(filesize($file))->toBeLessThan(100 * 1024)
            ->and(array_slice(getimagesize($file), 0, 2))->toBe([512, 512])->and(mime_content_type($file))->toBe('image/webp');
    }
})->with(array_keys(Stickers::SETS));

it('thanks after telling the order is printed, and uploads each sticker once', function (): void {
    app()->call([new NotifyOrderPrinted(printedOrder()->id), 'handle']);
    expect(sentKinds())->toBe(['text', 'upload', 'sticker'])->and(sentStickers())->toBe(['thanks']);

    app()->call([new NotifyOrderPrinted(printedOrder()->id), 'handle']);
    expect(sentKinds())->toBe(['text', 'upload', 'sticker', 'text', 'sticker']);
});

it('says the order was received after giving the folio', function (): void {
    $order = Order::factory()->create(['business_id' => $this->shop->id, 'location_id' => $this->location->id, 'customer_id' => $this->customer->id, 'status' => OrderStatus::Quoting, 'step' => OrderStep::Review, 'color' => false, 'copies' => 1]);
    app(OrderConversation::class)->handle($order, 'review:confirm');
    expect($order->fresh()->status)->toBe(OrderStatus::Confirmed)->and(sentKinds())->toBe(['text', 'upload', 'sticker'])->and(sentStickers())->toBe(['received']);
});

it('says a translation and a logo are paid', function (): void {
    $translation = Translation::create(['business_id' => $this->shop->id, 'provider_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'status' => TranslationStatus::AwaitingPayment, 'page_price' => 1]);
    app(TranslationDesk::class)->markPaid($translation, Translation::VIA_COUNTER);
    expect(sentKinds())->toBe(['text', 'upload', 'sticker'])->and(sentStickers())->toBe(['paid']);

    $logo = LogoOrder::create(['business_id' => $this->shop->id, 'provider_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'status' => LogoOrderStatus::Chosen, 'animation' => array_find(LogoAnimation::cases(), fn (LogoAnimation $animation): bool => ! $animation->needsSvg()), 'price' => 500, 'accepted_at' => now()]);
    app(LogoDesk::class)->markPaid($logo, LogoOrder::VIA_COUNTER);
    expect(sentStickers())->toBe(['paid', 'paid']);
});

it('barks when the customer says thanks', function (): void {
    $record = WhatsAppMessage::create(['business_id' => $this->shop->id, 'wa_message_id' => 'wamid.thanks', 'direction' => 'in', 'type' => 'text', 'status' => 'received',
        'payload' => ['message' => ['from' => '5217441234567', 'type' => 'text', 'text' => ['body' => 'Muchas gracias']], 'contact' => ['profile' => ['name' => 'Ana']]]]);
    app()->call([new ProcessIncomingWhatsAppMessage($record->id), 'handle']);
    expect(sentStickers())->toBe(['hello'])->and(array_slice(sentKinds(), -3))->toBe(['text', 'upload', 'sticker']);
});

it('sends only the text for a shop without a set', function (): void {
    $this->shop->update(['sticker_set' => null]);
    app()->call([new NotifyOrderPrinted(printedOrder()->id), 'handle']);
    expect(sentKinds())->toBe(['text']);
});

it('never breaks what the bot was doing when a sticker fails', function (Closure $media): void {
    $this->media = $media;
    app()->call([new NotifyOrderPrinted(printedOrder()->id), 'handle']);
    expect(sentStickers())->toBe([])->and(sentKinds()[0])->toBe('text');
})->with([
    'Meta refuses it' => [fn () => fn () => Http::response(['error' => ['message' => 'no']], 400)],
    'no connection' => [fn () => fn () => throw new ConnectionException('timeout')],
]);

it('chooses the set from the admin form', function (): void {
    $this->shop->update(['sticker_set' => null]);
    $save = fn (string $set) => $this->actingAs(User::factory()->superadmin()->create())->put(route('admin.businesses.update', $this->shop), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'sticker_set' => $set,
    ]);
    $save('gabbana')->assertSessionHasNoErrors();
    expect($this->shop->fresh()->sticker_set)->toBe('gabbana');
    $this->get(route('admin.businesses.edit', $this->shop))->assertOk()->assertSee('Perrita Gabbana');
    $save('gatito')->assertSessionHasErrors('sticker_set');
    $save('')->assertSessionHasNoErrors();
    expect($this->shop->fresh()->sticker_set)->toBeNull();
});
