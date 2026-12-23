<?php

use App\Enums\BusinessPlan;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\PrintJobStatus;
use App\Enums\QrSource;
use App\Jobs\NotifyOrderPrinted;
use App\Jobs\NotifyShopOfOrder;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Jobs\SummarizeOrder;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\QrScan;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Alerts\TelegramClient;
use App\Services\Bot\OrderConversation;
use App\Services\Documents\PdfTools;
use App\Services\Documents\ShopLegend;
use App\Services\PrintJobService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| Shops served by another shop's bot: customers write to the host's number, pick
| up at the shop, and the shop sets the price at its own counter.
*/

beforeEach(function () {
    // A Wednesday at 11 am, with the shops open.
    $this->travelTo(Carbon::parse('2026-12-09 11:00', 'America/Mexico_City'));
    config([
        'whatsapp.token' => 'token',
        'whatsapp.base_url' => 'https://graph.facebook.com',
        'whatsapp.api_version' => 'v25.0',
        'whatsapp.collect_seconds' => 15,
    ]);
    Storage::fake(config('printing.disk'));
    Queue::fake([NotifyShopOfOrder::class, NotifyOrderPrinted::class]);
    Http::fake([
        '*/media' => Http::response(['id' => 'media-preview']),
        // The file itself first: "*/doc-1" would match its address too.
        'https://lookaside.fbsbx.com/doc-1' => fn () => Http::response(file_get_contents(base_path('tests/Fixtures/one-page.pdf'))),
        '*/doc-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/doc-1', 'mime_type' => 'application/pdf', 'file_size' => 900]),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);

    $this->host = Business::factory()->create(['name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'bot_whatsapp' => '7411370495']);
    $this->hostLocation = Location::factory()->create(['business_id' => $this->host->id]);
    Printer::factory()->create(['location_id' => $this->hostLocation->id, 'supports_color' => true]);

    $this->shop = Business::factory()->create([
        'name' => 'Papelería Lupita', 'subdomain' => 'lupita', 'plan' => BusinessPlan::Support,
        'host_business_id' => $this->host->id, 'address' => 'Av. Juárez 12',
    ]);
    $this->shopLocation = Location::factory()->create(['business_id' => $this->shop->id]);
});

/**
 * A message to the host's number, processed right away like the webhook does.
 *
 * @param  array<string, mixed>  $message
 */
function hostReceives(array $message, string $from = '5217441234567'): void
{
    $payload = whatsAppWebhook('100200300', [$message], $from)['entry'][0]['changes'][0]['value'];
    $record = WhatsAppMessage::create([
        'business_id' => test()->host->id,
        'wa_message_id' => $payload['messages'][0]['id'],
        'direction' => 'in',
        'type' => $message['type'],
        'status' => 'received',
        'payload' => ['message' => $payload['messages'][0], 'contact' => $payload['contacts'][0]],
    ]);

    ProcessIncomingWhatsAppMessage::dispatchSync($record->id);
}

/**
 * @return list<array<string, mixed>>
 */
function hostedBotMessages(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/messages') && isset($request['type']))
        ->map(fn (Request $request): array => $request->data())
        ->values()
        ->all();
}

function lastHostedMessage(): array
{
    return collect(hostedBotMessages())->last();
}

function messageText(array $message): string
{
    return $message['text']['body'] ?? $message['interactive']['body']['text'] ?? '';
}

/**
 * An order at a shop whose files arrived a while ago.
 */
function hostedOrder(Business $shop, Location $location, Customer $customer): Order
{
    $order = Order::factory()->create([
        'business_id' => $shop->id, 'location_id' => $location->id, 'customer_id' => $customer->id,
        'last_file_at' => now()->subSeconds(30),
    ]);
    $disk = Storage::disk(config('printing.disk'));
    $disk->put($order->storageDir().'/tarea.pdf', pdfWithColor([1, 0]));
    $order->files()->create([
        'kind' => OrderFileKind::Pdf, 'original_name' => 'tarea.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1,
        'path' => $order->storageDir().'/tarea.pdf', 'pages' => 2,
        'page_color_areas' => app(PdfTools::class)->colorAreas($disk->path($order->storageDir().'/tarea.pdf')),
    ]);
    WhatsAppMessage::create([
        'business_id' => test()->host->id, 'customer_id' => $customer->id, 'wa_message_id' => 'wamid.in.'.fake()->uuid(),
        'direction' => 'in', 'type' => 'document', 'status' => 'processed',
    ]);

    return $order;
}

function answerOrder(Order $order, string $input): Order
{
    app(OrderConversation::class)->handle($order->fresh(['files', 'business', 'customer', 'location']), $input);

    return $order->fresh();
}

describe('the shop', function () {
    it('stays anonymous on the "Apoyo" plan and lives inside its host', function () {
        $legend = (fn () => [$this->shop, $this->phone, $this->link])->call(ShopLegend::for($this->shop, QrSource::Raffle));

        expect($this->shop->watermarkText())->toBe('Papelería')
            ->and($legend)->toBe(['Papelería', null, null])
            ->and($this->shop->url('/print'))->toBe($this->host->url('/print'))
            ->and($this->shop->pickupLink())->toBe($this->host->url('/s/lupita'))
            ->and($this->shop->showsPrices())->toBeFalse()
            ->and(Business::resolveFromHost('lupita.'.config('printing.base_domain')))->toBeNull()
            ->and(Business::resolveFromHost('gabbana.'.config('printing.base_domain'))?->id)->toBe($this->host->id);
    });

    it('shows its name and QR on the "Paquete" plan, still without prices', function () {
        $this->shop->update(['plan' => BusinessPlan::Package, 'watermark_text' => null]);
        $legend = (fn () => [$this->shop, $this->phone, $this->link])->call(ShopLegend::for($this->shop->fresh(), QrSource::Raffle));

        expect($this->shop->fresh()->watermarkText())->toBe('Papelería Lupita')
            ->and($legend)->toBe(['Papelería Lupita', '7411370495', $this->shop->fresh()->url('/s/lupita')])
            ->and($this->shop->fresh()->showsPrices())->toBeFalse()
            ->and(Business::resolveFromHost('lupita.'.config('printing.base_domain'))?->id)->toBe($this->shop->id);
    });

    it('keeps the host as it was', function () {
        expect($this->host->watermarkText())->toBe('Papelería Gabbana')
            ->and($this->host->showsPrices())->toBeTrue()
            ->and($this->host->sender()->id)->toBe($this->host->id)
            ->and($this->shop->sender()->id)->toBe($this->host->id);
    });
});

describe('the bot', function () {
    it('asks a new customer where they pick up, then greets them for that shop', function () {
        hostReceives(['type' => 'text', 'text' => ['body' => 'Hola']]);

        $list = lastHostedMessage()['interactive'];
        expect($list['type'])->toBe('list')
            ->and($list['body']['text'])->toContain('¿en qué papelería vas a recoger')
            ->toContain('• Papelería Lupita: Av. Juárez 12')
            ->and(collect($list['action']['sections'][0]['rows'])->pluck('id')->all())->toBe(["pickup:{$this->host->id}", "pickup:{$this->shop->id}"]);

        hostReceives(['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => "pickup:{$this->shop->id}", 'title' => 'Papelería Lupita']]]);

        $customer = Customer::firstWhere('phone', '7441234567');
        expect($customer->business_id)->toBe($this->host->id)
            ->and($customer->pickup_business_id)->toBe($this->shop->id)
            ->and(messageText(lastHostedMessage()))->toStartWith('Hola, soy tu asistente para imprimir. Mándame tus archivos o tus fotos y te los dejo listos para recoger en *Papelería Lupita* (Av. Juárez 12).')
            ->not->toContain('cuánto cuesta')
            ->not->toContain('Gabbana');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/100200300/messages'));
    });

    it('takes the shop from its QR without asking', function () {
        hostReceives(['type' => 'text', 'text' => ['body' => $this->shop->pickupMessage()]]);

        expect(Customer::firstWhere('phone', '7441234567')->pickup_business_id)->toBe($this->shop->id)
            ->and(messageText(lastHostedMessage()))->toContain('recoger en *Papelería Lupita*');
    });

    it('does not ask who already ordered at the host', function () {
        $customer = Customer::factory()->create(['business_id' => $this->host->id, 'phone' => '7441234567']);
        Order::factory()->create(['business_id' => $this->host->id, 'location_id' => $this->hostLocation->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Confirmed, 'confirmed_at' => now()->subDay()]);

        hostReceives(['type' => 'text', 'text' => ['body' => 'Hola']]);

        expect(messageText(lastHostedMessage()))->toStartWith('Hola, soy el asistente de Papelería Gabbana. Mándame tus archivos')
            ->toContain('cuánto cuesta');
    });

    it('does not ask when the host serves no other shop', function () {
        $this->shop->update(['is_active' => false]);

        hostReceives(['type' => 'text', 'text' => ['body' => 'Hola']]);

        expect(lastHostedMessage()['interactive']['type'])->toBe('button');
    });

    it('puts the files of a customer who picks up at the shop in an order of the shop', function () {
        Customer::factory()->create(['business_id' => $this->host->id, 'phone' => '7441234567', 'pickup_business_id' => $this->shop->id, 'pickup_chosen_at' => now()]);

        hostReceives(['type' => 'document', 'document' => ['id' => 'doc-1', 'filename' => 'tarea.pdf', 'mime_type' => 'application/pdf']]);

        expect(Order::sole())->business_id->toBe($this->shop->id)->location_id->toBe($this->shopLocation->id);
    });
});

describe('an order picked up at the shop', function () {
    beforeEach(function () {
        $this->customer = Customer::factory()->create(['business_id' => $this->host->id, 'phone' => '7441234567', 'wa_id' => '5217441234567', 'pickup_business_id' => $this->shop->id, 'pickup_chosen_at' => now()]);
    });

    it('shows no price, says where to pick it up and tells the shop', function () {
        $order = hostedOrder($this->shop, $this->shopLocation, $this->customer);

        SummarizeOrder::dispatchSync($order->id);
        expect(messageText(lastHostedMessage()))->toBe('¿En blanco y negro o a color?');

        answerOrder($order, 'color:1');
        $order = answerOrder($order, 'copies:1');
        $review = lastHostedMessage()['interactive'];

        expect($order->step)->toBe(OrderStep::Review)
            ->and($review['body']['text'])->toBe("• tarea.pdf · 2 págs. (1 color, 1 sin color)\nColor · 1 copia\n\nLo recoges en *Papelería Lupita* (Av. Juárez 12); ahí te dan el precio.")
            ->and($review['footer']['text'])->toBe('El precio te lo dan en la papelería.');

        $order = answerOrder($order, 'review:confirm');

        expect($order->status)->toBe(OrderStatus::Confirmed)
            ->and(messageText(lastHostedMessage()))->toBe("Listo. Tu folio es *{$order->folio}*. Pasa a recogerlo a *Papelería Lupita* (Av. Juárez 12); ahí te dan el precio.")
            ->and($order->printJobs()->pluck('status')->unique()->all())->toBe([PrintJobStatus::Ready]);
        Queue::assertPushed(NotifyShopOfOrder::class, fn ($job) => $job->orderId === $order->id);
        Http::assertNotSent(fn (Request $request) => str_contains(json_encode($request->data()), '$'));
    });

    it('does not ask again for a shop chosen the same day, from the QR or an earlier order', function () {
        $this->customer->update(['pickup_chosen_at' => now()->subHours(23)]);
        $order = hostedOrder($this->shop, $this->shopLocation, $this->customer);

        SummarizeOrder::dispatchSync($order->id);

        expect($order->fresh()->step)->not->toBe(OrderStep::Pickup)
            ->and(messageText(lastHostedMessage()))->toBe('¿En blanco y negro o a color?');
    });

    it('asks a customer who picked up there before whether it is the same shop', function () {
        $this->customer->update(['pickup_chosen_at' => now()->subWeek()]);
        $order = hostedOrder($this->shop, $this->shopLocation, $this->customer);

        SummarizeOrder::dispatchSync($order->id);
        $ask = lastHostedMessage()['interactive'];
        expect($order->fresh()->step)->toBe(OrderStep::Pickup)
            ->and($ask['body']['text'])->toBe('¿Lo recoges en *Papelería Lupita* (Av. Juárez 12)?')
            ->and(collect($ask['action']['buttons'])->pluck('reply.id')->all())->toBe(['pickup:keep', 'pickup:other']);

        answerOrder($order, 'pickup:keep');
        expect(messageText(lastHostedMessage()))->toBe('¿En blanco y negro o a color?');
    });

    it('moves the order to the host when the customer picks up there instead', function () {
        $this->customer->update(['pickup_chosen_at' => now()->subWeek()]);
        $order = hostedOrder($this->shop, $this->shopLocation, $this->customer);
        SummarizeOrder::dispatchSync($order->id);

        answerOrder($order, 'pickup:other');
        expect(lastHostedMessage()['interactive']['type'])->toBe('list');

        $order = answerOrder($order, "pickup:{$this->host->id}");

        expect($order)->business_id->toBe($this->host->id)->location_id->toBe($this->hostLocation->id)
            ->and($this->customer->fresh()->pickup_business_id)->toBeNull();
        answerOrder($order, 'color:0');
        answerOrder($order, 'copies:1');
        expect(lastHostedMessage()['interactive']['body']['text'])->toContain('*Total: $2*');
    });
});

describe('the shop\'s counter', function () {
    beforeEach(function () {
        onBusiness($this->host);
        $this->operator = User::factory()->create(['business_id' => $this->shop->id]);
        $customer = Customer::factory()->create(['business_id' => $this->host->id, 'phone' => '7441234567', 'profile_name' => 'Ana']);
        $this->order = Order::factory()->create([
            'business_id' => $this->shop->id, 'location_id' => $this->shopLocation->id, 'customer_id' => $customer->id,
            'status' => OrderStatus::Confirmed, 'color' => true, 'copies' => 1, 'total' => 8, 'confirmed_at' => now(), 'folio' => 'F-4567',
        ]);
        Storage::disk(config('printing.disk'))->put($this->order->storageDir().'/a.pdf', file_get_contents(base_path('tests/Fixtures/one-page.pdf')));
        $this->order->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => 'tarea.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'path' => $this->order->storageDir().'/a.pdf', 'pages' => 1]);
        app(PrintJobService::class)->submitForOrder($this->order->load(['location', 'customer']), $this->order->storageDir().'/a.pdf', 'tarea.pdf', 1, true, 8);
    });

    it('is the shop\'s own on the host\'s address, without a price', function () {
        $hostOrder = Order::factory()->create(['business_id' => $this->host->id, 'location_id' => $this->hostLocation->id, 'status' => OrderStatus::Confirmed, 'confirmed_at' => now(), 'folio' => 'G-1111']);

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.index'))
            ->assertOk()
            ->assertSee('Papelería Lupita')
            ->assertSee('#F-4567')
            ->assertSee('Sin precio')
            ->assertSee('Abrir para imprimir')
            ->assertSee(route('operator.orders.open', $this->order), false)
            ->assertSee('data-by-hand="1"', false)
            ->assertDontSee('#G-1111');

        // Without a printer it still links its Telegram for the new-order notices.
        config(['services.telegram.token' => 'tg-token', 'services.telegram.username' => 'avisos_bot']);
        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.index'))
            ->assertSee('Conectar mi Telegram')
            ->assertSee('cuando llega un pedido nuevo por WhatsApp')
            ->assertDontSee('Imprimir ahora');

        $this->actingAs($this->operator)->get(route('operator.orders.download', $hostOrder))->assertNotFound();
    });

    it('opens the order\'s PDF to print it from the browser', function () {
        $this->actingAs($this->operator)
            ->get(route('operator.orders.open', $this->order))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    });

    it('charges the price the shop writes and marks it printed by hand', function () {
        $this->actingAs($this->operator)
            ->post(route('operator.orders.charge', $this->order), ['amount' => '12'])
            ->assertRedirect(route('operator.print-jobs.index'));

        $order = $this->order->fresh('printJobs');
        expect((float) $order->charged_total)->toBe(12.0)
            ->and($order->paid_at)->not->toBeNull()
            ->and($order->printJobs->pluck('status')->unique()->all())->toBe([PrintJobStatus::Printed]);
        Queue::assertNotPushed(NotifyOrderPrinted::class);
    });

    it('stays out of reach of the host\'s operators', function () {
        $hostOperator = User::factory()->create(['business_id' => $this->host->id]);

        $this->actingAs($hostOperator)->get(route('operator.print-jobs.index'))->assertOk()->assertDontSee('#F-4567');
        $this->actingAs($hostOperator)->post(route('operator.orders.charge', $this->order), ['amount' => '12'])->assertNotFound();
    });
});

it('opens the host bot\'s chat from the shop\'s QR, saying where the customer picks up', function () {
    onBusiness($this->host);

    $this->get('/s/lupita', ['User-Agent' => 'Mozilla/5.0'])
        ->assertRedirect('https://wa.me/527411370495?text='.rawurlencode('Hola, voy a recoger en Papelería Lupita (código de papelería: lupita)'));

    expect(QrScan::sole())->business_id->toBe($this->shop->id);
    $this->get('/s/otra')->assertRedirect(route('customer.uploads.create'));
});

it('tells the shop by Telegram that an order arrived', function () {
    config(['services.telegram.token' => 'tg-token', 'services.telegram.username' => 'avisos_bot']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    $this->shop->update(['telegram_chat_ids' => ['555']]);
    $customer = Customer::factory()->create(['business_id' => $this->host->id, 'phone' => '7441234567', 'profile_name' => 'Ana']);
    $order = hostedOrder($this->shop, $this->shopLocation, $customer);
    $order->update(['folio' => 'F-4567', 'color' => true, 'copies' => 2, 'status' => OrderStatus::Confirmed]);

    (new NotifyShopOfOrder($order->id))->handle(app(TelegramClient::class));

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.telegram.org')
        && $request['chat_id'] === '555'
        && str_contains($request['text'], 'Folio F-4567 · Ana · 744 123 4567')
        && str_contains($request['text'], 'Color · 2 copias')
        && str_contains($request['text'], $this->host->url('/print')));
});

describe('the superadmin', function () {
    beforeEach(function () {
        onPlatform();
        $this->admin = User::factory()->superadmin()->create();
    });

    it('creates an "Apoyo" shop served by another shop\'s bot, with its counter and its QR', function () {
        $this->actingAs($this->admin)->post(route('admin.businesses.store'), [
            'name' => 'Papelería Sol', 'subdomain' => 'sol', 'plan' => 'support', 'host_business_id' => $this->host->id,
            'address' => 'Calle 5', 'primary_color' => '#2457D6', 'is_active' => '1',
            'whatsapp_phone_number_id' => '999888777', 'bot_whatsapp' => '7440000000',
        ])->assertRedirect(route('admin.businesses.index'));

        $sol = Business::firstWhere('subdomain', 'sol');
        expect($sol)->plan->toBe(BusinessPlan::Support)->host_business_id->toBe($this->host->id)
            ->address->toBe('Calle 5')->whatsapp_phone_number_id->toBeNull()->bot_whatsapp->toBeNull()
            ->and($sol->locations()->sole()->address)->toBe('Calle 5');

        $this->actingAs($this->admin)->get(route('admin.businesses.qr', $sol))->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->actingAs($this->admin)->get(route('admin.businesses.index'))->assertSee('Apoyo · bot de Papelería Gabbana')->assertSee('Descargar QR');
    });

    it('needs the bot that serves an "Apoyo" shop', function () {
        $this->actingAs($this->admin)->post(route('admin.businesses.store'), [
            'name' => 'Papelería Sol', 'subdomain' => 'sol', 'plan' => 'support', 'primary_color' => '#2457D6', 'is_active' => '1',
        ])->assertSessionHasErrors(['host_business_id' => 'En Apoyo, elige qué bot atiende a sus clientes.']);
    });

    it('keeps a shop that serves others on its own bot', function () {
        $other = Business::factory()->create(['whatsapp_phone_number_id' => '555666777']);

        $this->actingAs($this->admin)->put(route('admin.businesses.update', $this->host), [
            'name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'plan' => 'package', 'host_business_id' => $other->id,
            'primary_color' => '#C8157A', 'is_active' => '1',
        ])->assertSessionHasErrors('host_business_id');
    });

    it('creates an account for a shop\'s counter', function () {
        $this->actingAs($this->admin)->post(route('admin.businesses.users.store', $this->shop), [
            'user_name' => 'Lupe', 'user_email' => 'Lupe@example.com', 'user_password' => 'secreta123',
        ])->assertRedirect(route('admin.businesses.edit', $this->shop));

        expect(User::firstWhere('email', 'lupe@example.com'))->business_id->toBe($this->shop->id)->isSuperadmin()->toBeFalse();
    });
});

describe('changing the shop where they pick up', function () {
    beforeEach(function () {
        $this->customer = Customer::factory()->create(['business_id' => $this->host->id, 'phone' => '7441234567', 'wa_id' => '5217441234567', 'pickup_business_id' => $this->shop->id, 'pickup_chosen_at' => now()]);
        $this->write = fn (string $text) => hostReceives(['type' => 'text', 'text' => ['body' => $text]]);
        $this->pick = fn (Business $shop) => hostReceives(['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => "pickup:{$shop->id}", 'title' => $shop->name]]]);
        $this->asked = fn (): array => collect(lastHostedMessage()['interactive']['action']['sections'][0]['rows'] ?? [])->pluck('id')->all();
    });

    it('goes back to the bot\'s own shop with the message of its page', function () {
        onBusiness($this->host);
        expect((string) $this->get('/bot')->assertOk()->getContent())->toContain('text='.rawurlencode($this->host->pickupMessage()));

        ($this->write)($this->host->pickupMessage());
        expect($this->customer->fresh()->shopFor($this->host)->id)->toBe($this->host->id)
            ->and(messageText(lastHostedMessage()))->toContain('Papelería Gabbana');
    });

    it('saves a new customer the question, coming from the page', function () {
        $this->customer->update(['pickup_business_id' => null, 'pickup_chosen_at' => null]);
        ($this->write)($this->host->pickupMessage());
        expect(messageText(lastHostedMessage()))->toStartWith('Hola, soy')->not->toContain('¿en qué papelería');
    });

    it('lists the shops when they ask to change, then greets from the new one', function () {
        ($this->write)('Cambiar papelería');
        expect(($this->asked)())->toBe(["pickup:{$this->host->id}", "pickup:{$this->shop->id}"]);
        ($this->pick)($this->host);
        expect($this->customer->fresh()->pickup_business_id)->toBeNull()->and(messageText(lastHostedMessage()))->toContain('Papelería Gabbana');
    });

    it('moves the order being asked about, and goes on with it', function (string $how) {
        $order = hostedOrder($this->shop, $this->shopLocation, $this->customer);
        app(OrderConversation::class)->start($order);
        if ($how === 'command') {
            ($this->write)('quiero cambiar de papelería');
            expect($order->fresh()->step)->toBe(OrderStep::Pickup);
            ($this->pick)($this->host);
        } else {
            ($this->write)($this->host->pickupMessage());
        }
        $order->refresh();
        expect($order->business_id)->toBe($this->host->id)->and($order->location_id)->toBe($this->hostLocation->id)
            ->and($order->status)->toBe(OrderStatus::Quoting)->and($order->step)->not->toBe(OrderStep::Pickup)
            ->and(lastHostedMessage()['type'])->toBe('interactive');
    })->with(['command', 'page']);

    it('moves an order still getting files', function () {
        $order = hostedOrder($this->shop, $this->shopLocation, $this->customer);
        ($this->write)('otra papelería');
        ($this->pick)($this->host);
        expect($order->fresh()->business_id)->toBe($this->host->id)->and(messageText(lastHostedMessage()))->toContain('Listo, recoges en *Papelería Gabbana*');
    });

    it('means nothing to a bot with one shop', function () {
        $this->shop->update(['is_active' => false]);
        ($this->write)('cambiar papelería');
        expect(($this->asked)())->toBe([]);
    });

    it('knows the words', function (string $text, bool $changes) {
        expect(ProcessIncomingWhatsAppMessage::changesPickup($text))->toBe($changes);
    })->with([
        ['Cambiar papelería', true], ['cambiar de papeleria.', true], ['¿Puedo cambiar de sucursal?', true], ['otra papelería', true],
        ['cambiar', false], ['¿venden artículos de papelería?', false], ['quiero otra papeleta', false], ['otra copia', false],
    ]);
});
