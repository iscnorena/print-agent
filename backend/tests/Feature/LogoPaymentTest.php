<?php

use App\Enums\BusinessPlan;
use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Bot\LogoConversation;
use App\Services\Logos\LogoDesk;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
| A chosen logo: payment, the clean videos, their delivery and the counter's "Logos".
*/

beforeEach(function () {
    Storage::fake('local');
    $this->freezeSecond();
    config([
        'whatsapp.token' => 'token',
        'whatsapp.base_url' => 'https://graph.facebook.com',
        'whatsapp.api_version' => 'v25.0',
        'logos.token_hash' => hash('sha256', 'secreto'),
        'services.telegram.token' => 'tg-token',
        'services.telegram.username' => 'avisos_bot',
        'services.mercadopago.token' => null,
        'services.mercadopago.webhook_secret' => null,
    ]);
    $this->order = ['status' => 'processed', 'status_detail' => 'accredited', 'currency' => 'MXN', 'total_paid_amount' => '500.00', 'transactions' => ['payments' => [['status' => 'processed', 'reference_id' => '1234']]]];
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true]),
        'api.mercadopago.com/v1/orders' => fn (Request $request) => Http::response(['id' => 'ORD0'.substr((string) $request->header('X-Idempotency-Key')[0], -1), 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=1']),
        'api.mercadopago.com/v1/orders/*' => fn () => Http::response($this->order),
        'api.mercadopago.com/v1/payments/*' => Http::response(['fee_details' => [['fee_payer' => 'collector', 'amount' => 0.35], ['fee_payer' => 'payer', 'amount' => 9]]]),
        'graph.facebook.com/*/media' => Http::response(['id' => 'uploaded-1']),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);
    $this->gabbana = Business::factory()->create([
        'name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'bot_whatsapp' => '7410000000',
        'telegram_chat_ids' => ['111'], 'offers_logo' => true,
    ]);
    Location::factory()->create(['business_id' => $this->gabbana->id]);
    $this->customer = Customer::factory()->create(['business_id' => $this->gabbana->id, 'phone' => '7441234567', 'wa_id' => '5217441234567', 'profile_name' => 'Ana']);
    $this->desk = app(LogoDesk::class);
    customerWrote();
});

/** Opens WhatsApp's 24 hours. */
function customerWrote(): void
{
    WhatsAppMessage::create([
        'business_id' => test()->gabbana->id, 'customer_id' => test()->customer->id, 'wa_message_id' => 'wamid.'.fake()->uuid(),
        'direction' => 'in', 'type' => 'text', 'status' => 'processed', 'payload' => [],
    ]);
}

function chosenLogo(?Business $shop = null, ?string $warning = null): LogoOrder
{
    $order = test()->desk->start($shop ?? test()->gabbana, test()->customer);
    test()->desk->keepLogo($order, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>', 'logo.svg');
    test()->desk->request($order, LogoAnimation::Pieces);
    $sample = workerMakes($warning !== null ? ['estado' => 'revisar', 'avisos' => [$warning]] : ['estado' => 'listo']);
    if ($warning !== null) {
        test()->desk->resolve($sample, null);
    }
    test()->desk->choose($order->refresh(), $sample->refresh());

    return $order->refresh();
}

/**
 * @param  array<string, mixed>  $report
 */
function workerMakes(array $report = ['estado' => 'listo'], bool $upload = true): LogoRender
{
    $job = test()->withToken('secreto')->postJson('/api/logos/siguiente')->assertOk()->json();
    foreach ($upload ? $job['formatos'] : [] as $format) {
        test()->call('PUT', "/api/logos/{$job['id']}/video/{$format}", server: ['HTTP_AUTHORIZATION' => 'Bearer secreto'], content: "\0\0\0\x18ftypisom-{$job['tipo']}-{$format}")->assertNoContent();
    }
    test()->postJson("/api/logos/{$job['id']}/estado", $report)->assertNoContent();
    test()->flushHeaders();

    return LogoRender::findOrFail($job['id']);
}

function sentByBot(): string
{
    return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/messages') && isset($request['type']))
        ->map(fn (array $pair): string => json_encode($pair[0][$pair[0]['type']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("\n");
}

function atCounter(?Business $business = null): void
{
    $business ??= test()->gabbana;
    onBusiness(test()->gabbana);
    test()->actingAs(User::factory()->create(['business_id' => $business->id]));
}

it('charges at the counter, then sends both clean videos by itself', function () {
    $order = chosenLogo();
    expect((float) $order->price)->toBe(500.0)
        ->and(sentByBot())->toContain("Tu folio es *L{$order->id}-4567*")->toContain('Paga $500 en el mostrador de *Papelería Gabbana*')->not->toContain('mercadopago');

    atCounter();
    $this->get(route('operator.print-jobs.logos'))->assertOk()->assertSee($order->folio)->assertSee('Ya pagó $500')->assertSee('Ana');
    $this->post(route('operator.print-jobs.logos.paid', $order))->assertRedirect();
    $this->post(route('operator.print-jobs.logos.paid', $order))->assertRedirect();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Paid)
        ->and($order->paid_via)->toBe(LogoOrder::VIA_COUNTER)
        ->and($order->renders()->where('is_final', true)->count())->toBe(1)
        ->and(substr_count(sentByBot(), 'Recibimos tu pago'))->toBe(1);

    $final = workerMakes();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Delivered)
        ->and(Storage::disk('local')->get($final->video_path))->toEndWith('final-cuadrado')
        ->and(Storage::disk('local')->get($final->vertical_path))->toEndWith('final-vertical')
        ->and(sentByBot())->toContain('Para publicaciones')->toContain('Para historias y estados');

    $this->get(route('operator.print-jobs.logos'))->assertSee('Entregado')->assertSee('1 pagado');
    $this->get(route('operator.print-jobs.logos.video', [$order, $final->id, 'vertical']))->assertOk()->assertHeader('Content-Type', 'video/mp4');
    $this->get(route('operator.print-jobs.logos.video', [$order, $final->id, 'vertical']).'?download=1')->assertDownload("logo-{$order->folio}-vertical.mp4");
    $this->get(route('operator.print-jobs.logos.original', $order))->assertDownload('logo.svg')->assertHeader('Content-Type', 'application/octet-stream');
});

it('takes online payments only signed, approved and complete, and once', function () {
    config(['services.mercadopago.token' => 'mp-token', 'services.mercadopago.webhook_secret' => 'secret']);
    $order = chosenLogo();
    expect(sentByBot())->toContain('Paga $500 en línea: https://www.mercadopago.com.mx/');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'v1/orders') && $request->header('X-Idempotency-Key') === ["logo-{$order->id}-1"]
        && $request['total_amount'] === '500.00' && $request['external_reference'] === "logo-{$order->id}" && ! str_contains($request->body(), 'Ana'));

    onPlatform();
    $notify = function (string $id, string $secret = 'secret') {
        $signature = hash_hmac('sha256', "id:{$id};request-id:req-1;ts:1700000000;", $secret);

        $response = $this->postJson("/api/webhook/mercadopago?data.id={$id}&type=order", ['type' => 'order', 'data' => ['id' => $id]], ['x-signature' => "ts=1700000000,v1={$signature}", 'x-request-id' => 'req-1']);
        runMercadoPagoNotices();

        return $response;
    };
    $this->order['external_reference'] = "logo-{$order->id}";
    $notify('ORD01', 'other')->assertUnauthorized();
    $this->order['status'] = 'action_required';
    $notify('ORD01')->assertOk();
    $this->order['status'] = 'processed';
    $this->order['total_paid_amount'] = '499.00';
    $notify('ORD01')->assertOk();
    expect($order->refresh()->paid_at)->toBeNull();

    $this->order['total_paid_amount'] = '500.00';
    $notify('ORD01')->assertOk();
    $notify('ORD01')->assertOk();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Paid)->and($order->payment_reference)->toBe('ORD01')
        ->and((float) $order->payment_fee)->toBe(0.35)
        ->and($order->renders()->where('is_final', true)->count())->toBe(1)
        ->and($order->paymentEvents->pluck('event')->all())->toBe(['link_created', 'not_paid', 'amount_mismatch', 'paid']);

    // A second, different payment is for a person to see.
    $notify('ORD02')->assertOk();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'telegram') && str_contains($request['text'], 'ORD02'));
});

it('goes on with a logo paid online after it was cancelled', function () {
    $order = chosenLogo();
    $this->desk->cancel($order);
    expect($this->desk->markPaid($order, LogoOrder::VIA_COUNTER))->toBeFalse()
        ->and($this->desk->markPaid($order, LogoOrder::VIA_MERCADO_PAGO, '900'))->toBeTrue()
        ->and($order->refresh()->status)->toBe(LogoOrderStatus::Paid);
});

it('keeps the price the customer was told', function () {
    $order = chosenLogo();
    $this->gabbana->update(['price_logo' => 800]);

    expect((float) $order->refresh()->price)->toBe(500.0);
});

it('does not ask again about a warning the sample already had', function () {
    $order = chosenLogo(warning: 'El logo contrasta poco.');
    $this->desk->markPaid($order, LogoOrder::VIA_COUNTER);
    workerMakes(['estado' => 'revisar', 'avisos' => ['El logo contrasta poco.']]);

    expect($order->refresh()->status)->toBe(LogoOrderStatus::Delivered);
});

it('gives a paid one that fails to a person, who makes it again', function () {
    $order = chosenLogo();
    $this->desk->markPaid($order, LogoOrder::VIA_COUNTER);
    $final = workerMakes(['estado' => 'error', 'mensaje' => 'No se pudo.'], upload: false);
    expect($final->status)->toBe(LogoRenderStatus::Review)->and(sentByBot())->toContain('lo vea una persona')->not->toContain('No se pudo.');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'telegram') && str_contains($request['text'], 'Un logo pagado necesita que lo revises'));

    atCounter();
    $this->get(route('operator.print-jobs.logos'))->assertSee('Por revisar')->assertSee('No se pudo.')->assertSee('Hacerlo otra vez')->assertDontSee('Mandar así');
    $this->post(route('operator.print-jobs.logos.approve', $order))->assertConflict();
    $this->post(route('operator.print-jobs.logos.reject', $order), ['reason' => 'x'])->assertConflict();
    $this->post(route('operator.print-jobs.logos.cancel', $order))->assertConflict();
    $this->post(route('operator.print-jobs.logos.remake', $order))->assertRedirect();
    $this->post(route('operator.print-jobs.logos.remake', $order))->assertConflict();

    workerMakes();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Delivered);
});

it('does not deliver with one of the two videos missing', function () {
    $order = chosenLogo();
    $this->desk->markPaid($order, LogoOrder::VIA_COUNTER);
    $id = $this->withToken('secreto')->postJson('/api/logos/siguiente')->json('id');
    $this->call('PUT', "/api/logos/{$id}/video", server: ['HTTP_AUTHORIZATION' => 'Bearer secreto'], content: "\0\0\0\x18ftypisom")->assertNoContent();
    $this->postJson("/api/logos/{$id}/estado", ['estado' => 'listo'])->assertNoContent();

    expect(LogoRender::find($id)->status)->toBe(LogoRenderStatus::Review)->and($order->refresh()->status)->toBe(LogoOrderStatus::Paid);
});

it('looks at samples with warnings from the counter', function () {
    $order = $this->desk->start($this->gabbana, $this->customer);
    $this->desk->keepLogo($order, '<svg xmlns="http://www.w3.org/2000/svg"/>', 'logo.svg');
    $this->desk->request($order, LogoAnimation::Pieces);
    $sample = workerMakes(['estado' => 'revisar', 'avisos' => ['Contrasta poco.']]);

    atCounter();
    $this->get(route('operator.print-jobs.logos'))->assertOk()->assertSee("Muestra {$sample->id}")->assertSee('Contrasta poco.')->assertSee('Mandar así');
    $this->post(route('operator.print-jobs.logos.reject', $order))->assertSessionHasErrorsIn("logo{$order->id}", 'reason');
    $this->post(route('operator.print-jobs.logos.approve', $order))->assertRedirect();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Sampled)->and(sentByBot())->toContain('Muestra: Aparece por piezas')->toContain('Por $500');

    $this->desk->request($order, LogoAnimation::Drop);
    workerMakes(['estado' => 'revisar', 'avisos' => ['Raro.']]);
    $this->post(route('operator.print-jobs.logos.reject', $order), ['reason' => 'El fondo no se separa.'])->assertRedirect();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Choosing)->and(sentByBot())->toContain('El fondo no se separa.');
});

it('waits for the customer when WhatsApp is closed, and the counter can call them', function () {
    $order = chosenLogo();
    $this->travel(25)->hours();
    $this->desk->markPaid($order, LogoOrder::VIA_COUNTER);
    workerMakes();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Paid);

    atCounter();
    $this->get(route('operator.print-jobs.logos'))->assertSee('Avisarle por WhatsApp')->assertSee($order->noticeLink());
    $notice = rawurldecode(Str::after($order->noticeLink(), '?text='));
    $reply = rawurldecode(Str::after($notice, 'wa.me/527410000000?text='));
    expect($reply)->toBe("Hola, quiero recibir mi logo {$order->folio}");

    customerWrote();
    $conversation = app(LogoConversation::class);
    $conversation->tellPending($this->customer);
    $before = substr_count(sentByBot(), "\n");
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Delivered)
        ->and($conversation->handle($this->gabbana, $this->customer, $reply, false))->toBeTrue()
        // Nothing besides the videos.
        ->and(substr_count(sentByBot(), "\n"))->toBe($before);
});

it('marks one delivered by hand, and then says nothing more', function () {
    $order = chosenLogo();
    $this->travel(25)->hours();
    $this->desk->markPaid($order, LogoOrder::VIA_COUNTER);
    atCounter();
    $this->post(route('operator.print-jobs.logos.delivered', $order))->assertConflict();
    workerMakes();
    $this->post(route('operator.print-jobs.logos.delivered', $order))->assertRedirect();

    customerWrote();
    app(LogoConversation::class)->tellPending($this->customer);
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Delivered)->and(sentByBot())->not->toContain('Para publicaciones');
});

it('answers how a chosen logo is going, and cancels it before it is paid', function () {
    $conversation = app(LogoConversation::class);
    expect($conversation->handle($this->gabbana, $this->customer, '¿Cómo vas?', false))->toBeFalse();
    $order = chosenLogo();
    $ask = fn (string $text) => $conversation->handle($this->gabbana, $this->customer, $text, false);

    expect($ask('¿Cómo va mi logo?'))->toBeTrue()->and(sentByBot())->toContain('Tengo apartado tu logo');
    $ask(LogoConversation::CANCEL);
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Cancelled)->and(sentByBot())->toContain('cancelé tu logo');

    $paid = chosenLogo();
    $this->desk->markPaid($paid, LogoOrder::VIA_COUNTER);
    expect($ask('Cómo vas?'))->toBeTrue()->and(sentByBot())->toContain('Ya casi están los videos');
    $ask(LogoConversation::CANCEL);
    expect($paid->refresh()->status)->toBe(LogoOrderStatus::Paid);
});

it('shows each logo only to the shop that charges it', function () {
    $shop = Business::factory()->create(['name' => 'Papelería Lupita', 'plan' => BusinessPlan::Support, 'host_business_id' => $this->gabbana->id, 'offers_logo' => true]);
    Location::factory()->create(['business_id' => $shop->id]);
    $order = chosenLogo($shop);
    expect($order->provider_id)->toBe($this->gabbana->id)->and($shop->sellsLogos())->toBeFalse();

    atCounter($shop);
    $this->post(route('operator.print-jobs.logos.paid', $order))->assertNotFound();
    $this->get(route('operator.print-jobs.logos.video', [$order, $order->sample()->id, 'cuadrado']))->assertNotFound();
    $this->get(route('operator.print-jobs.logos.original', $order))->assertNotFound();
    $this->get(route('operator.print-jobs.logos'))->assertOk()->assertDontSee($order->folio);

    atCounter();
    $this->get(route('operator.print-jobs.logos'))->assertSee('Pedido en Papelería Lupita');
});

it('cancels what nobody paid and never deletes one still to deliver', function () {
    $this->gabbana->update(['file_retention_days' => 1]);
    $unpaid = chosenLogo();
    $paid = chosenLogo();
    $this->desk->markPaid($paid, LogoOrder::VIA_COUNTER);
    $this->travel(25)->hours();
    workerMakes();
    $this->travel(5)->days();
    $this->artisan('files:purge')->assertSuccessful();
    expect($unpaid->refresh()->status)->toBe(LogoOrderStatus::Chosen)->and($unpaid->files_deleted_at)->toBeNull();

    $this->travel(1)->days();
    $this->artisan('files:purge')->assertSuccessful();
    expect($unpaid->refresh()->status)->toBe(LogoOrderStatus::Cancelled)->and($unpaid->files_deleted_at)->toBeNull();

    $this->travel(2)->days();
    $this->artisan('files:purge')->assertSuccessful();
    expect($unpaid->refresh()->files_deleted_at)->not->toBeNull()->and($paid->refresh()->files_deleted_at)->toBeNull();
});

it('turns logos on and sets their price from the platform\'s panel', function () {
    $admin = User::factory()->superadmin()->create();
    $shop = Business::factory()->create(['subdomain' => 'lupita']);
    expect($shop->fresh()->offers_logo)->toBeFalse()->and((float) $shop->fresh()->price_logo)->toBe(500.0);
    onPlatform();
    $put = fn (string $logo, string $price) => $this->actingAs($admin)->put(route('admin.businesses.update', $shop), [
        'name' => 'Lupita', 'subdomain' => 'lupita', 'primary_color' => '#C8157A', 'is_active' => '1', 'price_logo' => $price,
        'modules' => [...array_fill_keys(array_keys(Business::MODULES), 'on'), 'logo' => $logo],
    ]);

    $put('on', '650')->assertSessionHasNoErrors();
    expect($shop->fresh()->offers_logo)->toBeTrue()->and((float) $shop->fresh()->price_logo)->toBe(650.0);
    $put('off', '0')->assertSessionHasErrors('price_logo');
    $put('off', '650')->assertSessionHasNoErrors();
    expect($shop->fresh()->offers_logo)->toBeFalse();
    $this->get(route('admin.businesses.edit', $shop))->assertOk()->assertSee('Quién puede pedir logos animados');
});

it('takes a transfer for a logo once a person saw the deposit', function () {
    $this->gabbana->update(['transfer_bank' => 'BBVA', 'transfer_clabe' => '032180000118359719', 'transfer_holder' => 'Ana Pérez']);
    $order = chosenLogo();
    expect(sentByBot())->toContain('CLABE: 032180000118359719')->toContain("Concepto: L{$order->id}");
    Storage::disk('local')->put($path = $order->storageDir().'/comprobante.jpg', 'jpg');
    $order->update(['receipt_path' => $path, 'receipt_at' => now()]);

    atCounter();
    $this->get(route('operator.print-jobs.logos'))->assertOk()->assertSee('Ver comprobante')->assertSee('Pagó por transferencia');
    $this->get(route('operator.print-jobs.logos.receipt', $order))->assertOk();
    $this->post(route('operator.print-jobs.logos.paid', $order), ['via' => 'transfer'])->assertRedirect();
    expect($order->refresh()->status)->toBe(LogoOrderStatus::Paid)->and($order->paid_via)->toBe('transfer');
    $this->get(route('operator.print-jobs.logos'))->assertSee('Pagado por transferencia')->assertSee('$500 por transferencia');
});
