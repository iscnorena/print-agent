<?php

use App\Console\Commands\KeepTranslationWindows;
use App\Enums\BusinessPlan;
use App\Enums\TranslationStatus;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Jobs\ProcessMercadoPagoOrder;
use App\Jobs\QuoteTranslation;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderFile;
use App\Models\Translation;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Payments\MercadoPagoClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| English to Spanish: the customer orders and pays, a person at the provider shop translates
| outside the system, and the result goes out by WhatsApp and prints where it was ordered.
*/

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    $this->freezeSecond();
    config([
        'whatsapp.token' => 'token',
        'whatsapp.base_url' => 'https://graph.facebook.com',
        'whatsapp.api_version' => 'v25.0',
        'whatsapp.collect_seconds' => 0,
        'services.telegram.token' => 'tg-token',
        'services.telegram.username' => 'avisos_bot',
        'services.mercadopago.token' => null,
        'services.mercadopago.webhook_secret' => null,
    ]);
    $this->order = ['status' => 'processed', 'status_detail' => 'accredited', 'currency' => 'MXN', 'total_paid_amount' => '3.00', 'transactions' => ['payments' => [['status' => 'processed', 'reference_id' => '1234']]]];
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true]),
        'api.mercadopago.com/v1/orders' => fn (Request $request) => Http::response(['id' => 'ORD0'.substr((string) $request->header('X-Idempotency-Key')[0], -1), 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=1']),
        'api.mercadopago.com/v1/orders/*' => fn () => Http::response($this->order),
        'api.mercadopago.com/v1/payments/*' => Http::response(['fee_details' => [['fee_payer' => 'collector', 'amount' => 0.35], ['fee_payer' => 'payer', 'amount' => 9]]]),
        'lookaside.test/*' => Http::response(pdfWithColor([0, 0, 0])),
        'graph.facebook.com/*/media-*' => Http::response(['url' => 'https://lookaside.test/f', 'mime_type' => 'application/pdf', 'file_size' => 900]),
        'graph.facebook.com/*/media' => Http::response(['id' => 'uploaded-1']),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);

    $this->gabbana = Business::factory()->create(['name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'telegram_chat_ids' => ['111'], 'offers_translation' => true]);
    Location::factory()->create(['business_id' => $this->gabbana->id]);
});

/**
 * @param  array<string, mixed>|string  $message
 */
function customerSends(array|string $message): void
{
    $record = WhatsAppMessage::create([
        'business_id' => test()->gabbana->id, 'wa_message_id' => 'wamid.'.fake()->uuid(), 'direction' => 'in', 'type' => 'text', 'status' => 'received',
        'payload' => ['message' => ['from' => '5217441234567', ...(is_string($message) ? ['type' => 'text', 'text' => ['body' => $message]] : $message)], 'contact' => ['profile' => ['name' => 'Ana']]],
    ]);
    app()->call([new ProcessIncomingWhatsAppMessage($record->id), 'handle']);
}

function customerSendsPdf(string $id = 'media-1', string $name = 'manual.pdf'): void
{
    customerSends(['type' => 'document', 'document' => ['id' => $id, 'filename' => $name]]);
    // What the queue runs once the files stop arriving.
    if (($last = Translation::latest('id')->first()) !== null) {
        app()->call([new QuoteTranslation($last->id), 'handle']);
    }
}

function tapButton(string $id): void
{
    customerSends(['type' => 'interactive', 'interactive' => ['button_reply' => ['id' => $id]]]);
}

/**
 * Texts the bot sent, joined.
 */
function botSaid(): string
{
    return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/messages') && isset($request['type']))
        ->map(fn (array $pair): string => $pair[0]['text']['body'] ?? $pair[0]['interactive']['body']['text'] ?? ($pair[0]['document']['filename'] ?? ''))
        ->implode("\n---\n");
}

function orderedTranslation(array $attributes = []): Translation
{
    customerSends('¿Me pueden traducir un manual?');
    customerSendsPdf('media-'.fake()->unique()->numberBetween(1000, 99999));
    tapButton('translation-accept');
    $translation = Translation::latest('id')->first();
    $translation->update($attributes);

    return $translation;
}

it('quotes by page, and takes the order when the customer accepts', function () {
    customerSends('¿Me pueden traducir un manual?');
    customerSendsPdf();

    $translation = Translation::sole();
    expect($translation->status)->toBe(TranslationStatus::Quoted)
        ->and((float) $translation->total)->toBe(3.0)
        ->and(Order::count())->toBe(0)
        ->and(botSaid())->toContain('3 páginas × $1 = *$3*')->toContain('No es una traducción oficial')->toContain('Claude');

    tapButton('translation-accept');
    $translation->refresh();
    expect($translation->status)->toBe(TranslationStatus::AwaitingPayment)
        ->and($translation->folio)->toBe("T{$translation->id}-4567")
        ->and(botSaid())->toContain('Paga $3 en el mostrador de *Papelería Gabbana*')->not->toContain('mercadopago');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.telegram.org') && str_contains($request['text'], 'Nueva traducción'));
});

it('adds files sent after the price and quotes again', function () {
    customerSends('traducir');
    customerSendsPdf();
    customerSendsPdf('media-2', 'anexo.pdf');

    expect(Translation::sole()->files)->toHaveCount(2)
        ->and((float) Translation::sole()->total)->toBe(6.0)
        ->and(botSaid())->toContain('6 páginas × $1 = *$6*');
});

it('goes back to printing when they cancel or ask for something else', function () {
    customerSends('traducir');
    tapButton('translation-cancel');
    customerSendsPdf();
    expect(Translation::sole()->status)->toBe(TranslationStatus::Cancelled)->and(Order::count())->toBe(1);

    Order::query()->update(['status' => 'cancelled']);
    customerSends('traducir');
    customerSends('mejor quiero imprimir');
    customerSendsPdf('media-3');
    expect(Order::count())->toBe(2)->and(Translation::latest('id')->first()->files)->toBeEmpty();
});

it('only offers translations where they are turned on', function () {
    customerSends('hola');
    expect(botSaid())->toContain('También traduzco documentos del inglés al español');

    $this->gabbana->update(['offers_translation' => false]);
    customerSends('quiero una traducción');
    tapButton('act:translation');
    expect(Translation::count())->toBe(0);
});

it('answers how the translation is going', function () {
    orderedTranslation(['status' => 'in_progress', 'due_at' => now()->addDay()]);
    customerSends('¿Ya está mi traducción?');

    expect(Translation::count())->toBe(1)->and(botSaid())->toContain('sigue en proceso');
});

it('charges at the counter, then delivers the upload by WhatsApp and prints it', function () {
    $translation = orderedTranslation();
    onBusiness($this->gabbana);
    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]));

    $this->post(route('operator.print-jobs.translations.paid', $translation))->assertRedirect();
    $translation->refresh();
    expect($translation->status)->toBe(TranslationStatus::InProgress)
        ->and($translation->paid_via)->toBe('counter')
        ->and($translation->due_at->equalTo(now()->addDay()))->toBeTrue();

    $file = $translation->files->first();
    $this->get(route('operator.print-jobs.translations.original', [$translation, $file->id]))->assertOk()->assertDownload('manual.pdf');
    $this->post(route('operator.print-jobs.translations.finish', $translation))->assertSessionHasErrorsIn("translation{$translation->id}", 'results');
    $this->post(route('operator.print-jobs.translations.finish', $translation), ['results' => [$file->id => uploadOf(pdfWithColor([0, 0, 0, 0]), 'manual es.pdf')]])
        ->assertSessionHasNoErrors()->assertSessionHas('status', "Traducción {$translation->folio} enviada al cliente por WhatsApp.");

    expect($translation->fresh()->status)->toBe(TranslationStatus::Delivered)->and(botSaid())->toContain('manual (español).pdf');
    $this->get(route('operator.print-jobs.translations.result', [$translation, $file->id]))->assertOk();

    tapButton("translation-print:{$translation->id}");
    expect(Order::sole()->files->sole()->pages)->toBe(4)->and(Order::sole()->business_id)->toBe($this->gabbana->id);
});

it('waits for the next message when WhatsApp no longer lets the bot write', function () {
    $translation = orderedTranslation(['status' => 'in_progress', 'due_at' => now()->addDay()]);
    $this->travel(25)->hours();
    onBusiness($this->gabbana);
    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]))
        ->post(route('operator.print-jobs.translations.finish', $translation), ['results' => [$translation->files->first()->id => uploadOf(pdfWithColor([0]), 'es.pdf')]]);
    expect($translation->fresh()->status)->toBe(TranslationStatus::Ready);

    customerSends('hola');
    expect($translation->fresh()->status)->toBe(TranslationStatus::Delivered)->and(botSaid())->toContain('manual (español).pdf');
});

it('takes online payments only with a valid signature, accredited and complete, and once', function () {
    config(['services.mercadopago.token' => 'mp-token', 'services.mercadopago.webhook_secret' => 'secret']);
    $translation = orderedTranslation();
    expect($translation->payment_link)->toStartWith('https://www.mercadopago.com.mx/')->and(botSaid())->toContain('Paga $3 en línea')->toContain('La liga dura 48 horas');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'v1/orders') && $request->header('X-Idempotency-Key') === ["translation-{$translation->id}-1"]
        && $request['type'] === 'online' && $request['total_amount'] === '3.00' && $request['expiration_time'] === 'PT48H'
        && $request['external_reference'] === "translation-{$translation->id}" && $request['config']['statement_descriptor'] === 'Servicio de Papeleria' && ! str_contains($request->body(), 'Ana'));

    onPlatform();
    $notify = function (string $id, string $secret = 'secret') {
        $signature = hash_hmac('sha256', "id:{$id};request-id:req-1;ts:1700000000;", $secret);

        $response = $this->postJson("/api/webhook/mercadopago?data.id={$id}&type=order", ['type' => 'order', 'data' => ['id' => $id]], ['x-signature' => "ts=1700000000,v1={$signature}", 'x-request-id' => 'req-1']);
        runMercadoPagoNotices();

        return $response;
    };
    $this->order['external_reference'] = "translation-{$translation->id}";

    $notify('ORD01', 'other')->assertUnauthorized();
    // Old-style payment notices are not ours to act on.
    $this->postJson('/api/webhook/mercadopago?data.id=900&type=payment', [], ['x-signature' => 'ts=1700000000,v1='.hash_hmac('sha256', 'id:900;request-id:req-1;ts:1700000000;', 'secret'), 'x-request-id' => 'req-1'])->assertOk();
    Queue::assertNotPushed(ProcessMercadoPagoOrder::class);

    $this->order = ['status' => 'action_required', 'status_detail' => 'waiting_payment'] + $this->order;
    $notify('ORD01')->assertOk();
    $notify('ORD01')->assertOk();
    $this->order = ['status' => 'processed', 'status_detail' => 'accredited', 'total_paid_amount' => '1.00'] + $this->order;
    $notify('ORD01')->assertOk();
    expect($translation->fresh()->status)->toBe(TranslationStatus::AwaitingPayment);

    $this->order['total_paid_amount'] = '3.00';
    $notify('ORD01')->assertOk();
    $notify('ORD01')->assertOk();
    $translation->refresh();
    expect($translation->status)->toBe(TranslationStatus::InProgress)
        ->and($translation->payment_reference)->toBe('ORD01')
        ->and((float) $translation->payment_fee)->toBe(0.35)
        ->and(substr_count(botSaid(), 'Recibimos tu pago'))->toBe(1)
        ->and($translation->paymentEvents->pluck('event')->all())->toBe(['link_created', 'not_paid', 'amount_mismatch', 'paid']);

    // A second, different payment is for a person to see.
    $notify('ORD02')->assertOk();
    expect($translation->fresh()->payment_reference)->toBe('ORD01')
        ->and($translation->paymentEvents()->pluck('event')->last())->toBe('unexpected');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.telegram.org') && str_contains($request['text'], '(ORD02)'));
});

it('sends a new payment link when the customer asks after it expired', function () {
    config(['services.mercadopago.token' => 'mp-token', 'services.mercadopago.webhook_secret' => 'secret']);
    $translation = orderedTranslation();
    customerSends('¿ya está mi traducción?');
    expect(Http::recorded(fn (Request $request) => str_ends_with($request->url(), 'v1/orders')))->toHaveCount(1);

    $this->travel(49)->hours();
    onBusiness($this->gabbana);
    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]))
        ->get(route('operator.print-jobs.translations'))->assertOk()->assertDontSee('Liga de pago');
    customerSends('¿ya está mi traducción?');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'v1/orders') && $request->header('X-Idempotency-Key') === ["translation-{$translation->id}-2"]);
    expect($translation->fresh()->payment_order_id)->toBe('ORD02')
        ->and($translation->fresh()->hasLivePaymentLink())->toBeTrue()
        ->and(substr_count(botSaid(), 'Paga $3 en línea'))->toBe(3);
});

it('accepts a signature made with the order id as it comes', function () {
    $signature = hash_hmac('sha256', 'id:ORD01ABC;request-id:r;ts:1;', 'secret');
    expect(MercadoPagoClient::validSignature("ts=1,v1={$signature}", 'r', 'ORD01ABC', 'secret'))->toBeTrue()
        ->and(MercadoPagoClient::validSignature("ts=1,v1={$signature}", 'r', 'ORD01ABD', 'secret'))->toBeFalse();
});

it('refuses Mercado Pago notices while it is not set up', function () {
    onPlatform();
    $this->postJson('/api/webhook/mercadopago?data.id=ORD1&type=order')->assertServiceUnavailable();
});

it('lets a hosted shop order and print, while the host charges and translates', function () {
    $shop = Business::factory()->create(['name' => 'Papelería Lupita', 'subdomain' => 'lupita', 'plan' => BusinessPlan::Support, 'host_business_id' => $this->gabbana->id, 'offers_translation' => true]);
    Location::factory()->create(['business_id' => $shop->id]);
    $other = Business::factory()->create(['plan' => BusinessPlan::Support, 'host_business_id' => $this->gabbana->id, 'offers_translation' => true]);
    onBusiness($this->gabbana);
    $lupita = User::factory()->create(['business_id' => $shop->id]);

    $this->actingAs($lupita)->post(route('operator.print-jobs.translations.store'), ['phone' => '744 555 6677', 'files' => [uploadOf(pdfWithColor([0, 0]), 'guide.pdf')]])
        ->assertSessionHasErrorsIn('order', 'informed');
    $this->post(route('operator.print-jobs.translations.store'), ['phone' => '744 555 6677', 'name' => 'Luis', 'informed' => '1', 'files' => [uploadOf(pdfWithColor([0, 0]), 'guide.pdf')]])
        ->assertSessionHasNoErrors();

    $translation = Translation::sole();
    expect($translation->business_id)->toBe($shop->id)
        ->and($translation->provider_id)->toBe($this->gabbana->id)
        ->and((float) $translation->total)->toBe(2.0)
        ->and(Customer::sole()->business_id)->toBe($this->gabbana->id);

    $this->get(route('operator.print-jobs.translations'))->assertOk()->assertSee($translation->folio)->assertSee('Se paga en Papelería Gabbana')->assertDontSee('Ya pagó');
    $this->post(route('operator.print-jobs.translations.paid', $translation))->assertNotFound();
    $this->get(route('operator.print-jobs.translations.original', [$translation, $translation->files->first()->id]))->assertNotFound();

    $this->actingAs(User::factory()->create(['business_id' => $other->id]))
        ->get(route('operator.print-jobs.translations.result', [$translation, $translation->files->first()->id]))->assertNotFound();

    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]))
        ->get(route('operator.print-jobs.translations'))->assertOk()->assertSee('Se imprime en Papelería Lupita')->assertSee('Ya pagó $2');

    // The host turns it off: the shops it serves stop offering it too.
    $this->gabbana->update(['offers_translation' => false]);
    expect($shop->fresh()->translates())->toBeFalse();
});

it('cancels what nobody paid, deletes old files and never those still to translate', function () {
    $unpaid = orderedTranslation();
    $paid = orderedTranslation(['status' => 'in_progress', 'paid_at' => now(), 'due_at' => now()->addDay()]);
    $paidDir = $paid->storageDir();
    $this->travel(8)->days();
    $this->artisan('files:purge')->assertSuccessful();
    expect($unpaid->fresh()->status)->toBe(TranslationStatus::Cancelled)->and($unpaid->fresh()->files_deleted_at)->toBeNull();

    $this->travel(8)->days();
    $this->artisan('files:purge')->assertSuccessful();
    expect($unpaid->fresh()->files_deleted_at)->not->toBeNull()
        ->and(Storage::disk('local')->allFiles($unpaid->storageDir()))->toBeEmpty()
        ->and(Storage::disk('local')->allFiles($paidDir))->toHaveCount(1);
});

it('answers "¿cómo vas?" only to who waits for a translation', function (string $question) {
    orderedTranslation(['status' => 'in_progress', 'due_at' => now()->addDay()]);
    expect(botSaid())->toContain('escríbeme *¿cómo vas?*');
    customerSends($question);
    expect(botSaid())->toContain('sigue en proceso')->and(Translation::count())->toBe(1);

    Translation::query()->update(['status' => 'delivered', 'delivered_at' => now()->subDay()]);
    customerSends($question);
    expect(substr_count(botSaid(), 'sigue en proceso'))->toBe(1)->and(Translation::count())->toBe(1);
})->with(['¿Cómo vas?', 'ya está?', '¿Ya quedó?', 'y mi archivo?']);

it('asks before WhatsApp closes the chat, once, and the tap gets the delivery through', function () {
    $this->travelTo(Carbon::parse('2026-12-21 13:00', 'America/Mexico_City'));
    $translation = orderedTranslation(['status' => 'in_progress', 'due_at' => now()->addHours(30)]);
    $asked = fn (): int => substr_count(botSaid(), 'va en camino');

    $this->travelTo(Carbon::parse('2026-12-22 08:45', 'America/Mexico_City'));
    $this->artisan('translations:keep-windows')->assertSuccessful();
    expect($asked())->toBe(0);

    $this->travelTo(Carbon::parse('2026-12-22 09:15', 'America/Mexico_City'));
    $this->artisan('translations:keep-windows')->assertSuccessful();
    $this->artisan('translations:keep-windows')->assertSuccessful();
    expect($asked())->toBe(1);

    $this->travelTo(Carbon::parse('2026-12-22 10:00', 'America/Mexico_City'));
    tapButton('translation-keep');
    expect(botSaid())->toContain('sigue en proceso');

    // 29 hours after the order, yet within 24 of the tap.
    $this->travelTo(Carbon::parse('2026-12-22 18:00', 'America/Mexico_City'));
    onBusiness($this->gabbana);
    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]))
        ->post(route('operator.print-jobs.translations.finish', $translation), ['results' => [$translation->files->first()->id => uploadOf(pdfWithColor([0]), 'es.pdf')]]);
    expect($translation->fresh()->status)->toBe(TranslationStatus::Delivered);
});

it('never asks at night: it asks the evening before', function (string $wrote, string $asks) {
    $zone = 'America/Mexico_City';
    expect(KeepTranslationWindows::askAt(Carbon::parse($wrote, $zone)->utc())->format('Y-m-d H:i'))->toBe($asks);
})->with([
    'daytime' => ['2026-12-21 13:00', '2026-12-22 09:00'],
    'before opening' => ['2026-12-21 10:00', '2026-12-21 20:00'],
    'late at night' => ['2026-12-21 01:30', '2026-12-21 20:00'],
]);

it('gives the counter a notice whose link makes the bot deliver', function () {
    $this->gabbana->update(['bot_whatsapp' => '7410000000']);
    $translation = orderedTranslation(['status' => 'in_progress', 'due_at' => now()->addDay()]);
    $this->travel(25)->hours();
    onBusiness($this->gabbana);
    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]))
        ->post(route('operator.print-jobs.translations.finish', $translation), ['results' => [$translation->files->first()->id => uploadOf(pdfWithColor([0]), 'es.pdf')]]);
    $link = $translation->fresh()->noticeLink();
    expect($link)->toStartWith('https://wa.me/527441234567?text=');
    $this->get(route('operator.print-jobs.translations'))->assertOk()->assertSee('Avisarle por WhatsApp')->assertSee($link);

    // The text of the link inside the notice is what the customer sends to the bot.
    $notice = rawurldecode(Str::after($link, '?text='));
    expect($notice)->toContain('https://wa.me/527410000000?text=');
    $before = substr_count(botSaid(), '---');
    customerSends(rawurldecode(Str::after($notice, 'wa.me/527410000000?text=')));
    expect($translation->fresh()->status)->toBe(TranslationStatus::Delivered)
        ->and(Translation::count())->toBe(1)
        // The PDF and the question to print it, nothing else.
        ->and(substr_count(botSaid(), '---') - $before)->toBe(2);
});

/** The provider's account, and what Meta hands over for a picture. */
function withTransfers(): void
{
    test()->gabbana->update(['transfer_bank' => 'BBVA', 'transfer_clabe' => '032180000118359719', 'transfer_holder' => 'Ana Pérez']);
}

function customerSendsPicture(string $id, array $extra = []): void
{
    customerSends(['type' => 'image', 'image' => ['id' => $id, 'mime_type' => 'image/jpeg', ...$extra]]);
}

it('offers the transfer only to a provider with its account filled in', function () {
    orderedTranslation();
    expect(botSaid())->not->toContain('CLABE');

    withTransfers();
    $translation = orderedTranslation();
    expect(botSaid())->toContain('o por transferencia:')->toContain('CLABE: 032180000118359719')->toContain('A nombre de: Ana Pérez')
        ->toContain("Concepto: T{$translation->id}\n")->toContain('Te la entregamos 1 día después de tu pago');
});

it('keeps the picture sent while a translation waits for its payment as its receipt, and a person confirms it', function () {
    withTransfers();
    $translation = orderedTranslation();
    customerSendsPicture('media-receipt');

    $translation->refresh();
    expect($translation->receipt_media_id)->toBe('media-receipt')
        // It never pays by itself.
        ->and($translation->status)->toBe(TranslationStatus::AwaitingPayment)
        ->and($translation->paymentEvents->pluck('event')->all())->toBe(['receipt'])
        ->and(Order::count())->toBe(0)
        ->and(botSaid())->toContain("Recibí tu comprobante de *{$translation->folio}*");
    Storage::disk('local')->assertExists($translation->receipt_path);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.telegram.org') && str_contains($request['text'], 'Llegó el comprobante'));

    customerSends('¿cómo vas?');
    expect(botSaid())->toContain('Ya tengo tu comprobante de la traducción');

    onBusiness($this->gabbana);
    $this->actingAs(User::factory()->create(['business_id' => $this->gabbana->id]));
    $this->get(route('operator.print-jobs.translations'))->assertOk()->assertSee('Ver comprobante')->assertSee('Pagó por transferencia')->assertSee('Pagó en mostrador')->assertSee("con el concepto T{$translation->id} ", false);
    $this->get(route('operator.print-jobs.translations.receipt', $translation))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->post(route('operator.print-jobs.translations.paid', $translation), ['via' => 'transfer'])->assertRedirect();

    expect($translation->fresh()->status)->toBe(TranslationStatus::InProgress)->and($translation->fresh()->paid_via)->toBe('transfer')
        ->and(botSaid())->toContain('Recibimos tu pago');
    $this->get(route('operator.print-jobs.translations'))->assertSee('Pagada por transferencia')->assertSee('$3 por transferencia');
});

it('prints a file that was taken as a receipt by mistake', function () {
    withTransfers();
    $translation = orderedTranslation();
    customerSendsPicture('media-photo');
    $path = $translation->fresh()->receipt_path;
    tapButton("receipt-to-print:translation-{$translation->id}");

    expect($translation->fresh()->receipt_path)->toBeNull()->and($translation->fresh()->receipt_at)->toBeNull()
        ->and(Order::sole()->files()->sole()->wa_media_id)->toBe('media-photo');
    Storage::disk('local')->assertMissing($path);

    // The next ones follow it to the order.
    customerSendsPicture('media-photo-2');
    expect($translation->fresh()->receipt_path)->toBeNull()->and(Order::sole()->files()->count())->toBe(2);
});

it('does not take another customer\'s receipt out', function () {
    withTransfers();
    $translation = orderedTranslation();
    customerSendsPicture('media-receipt');
    $translation->update(['customer_id' => Customer::factory()->create(['business_id' => $this->gabbana->id, 'phone' => '7449999999'])->id]);
    tapButton("receipt-to-print:translation-{$translation->id}");

    expect($translation->fresh()->receipt_path)->not->toBeNull()->and(Order::count())->toBe(0);
});

it('goes on printing what is to print', function (Closure $before, array $extra, bool $isReceipt) {
    withTransfers();
    $translation = orderedTranslation();
    $before();
    customerSendsPicture('media-photo', $extra);

    expect($translation->fresh()->receipt_media_id === 'media-photo')->toBe($isReceipt)->and(OrderFile::where('wa_media_id', 'media-photo')->exists())->toBe(! $isReceipt);
})->with([
    'said they want to print' => [fn () => customerSends('quiero imprimir'), [], false],
    'said so, but the text says receipt' => [fn () => customerSends('quiero imprimir'), ['caption' => 'Mi comprobante'], true],
    'already sent the receipt' => [fn () => customerSendsPicture('media-receipt'), [], false],
    'asked how to pay again' => [function () {
        customerSends('quiero imprimir');
        customerSends('¿ya está mi traducción?');
    }, [], true],
    'the provider takes no transfers' => [fn () => test()->gabbana->update(['transfer_clabe' => null]), [], false],
]);

it('shows the receipt only to the shop that charges', function () {
    withTransfers();
    $translation = orderedTranslation();
    customerSendsPicture('media-receipt');
    $shop = Business::factory()->create(['subdomain' => 'lupita', 'plan' => BusinessPlan::Support, 'host_business_id' => $this->gabbana->id, 'offers_translation' => true]);
    $translation->update(['business_id' => $shop->id]);

    onBusiness($shop);
    $this->actingAs(User::factory()->create(['business_id' => $shop->id]));
    $this->get(route('operator.print-jobs.translations'))->assertOk()->assertSee($translation->folio)->assertDontSee('Ver comprobante')->assertDontSee('Pagó por transferencia');
    $this->get(route('operator.print-jobs.translations.receipt', $translation))->assertNotFound();
});

it('does not cancel an unpaid translation whose receipt nobody has checked', function () {
    withTransfers();
    $forgotten = orderedTranslation();
    $sent = orderedTranslation();
    customerSendsPicture('media-receipt');
    $this->travel(8)->days();
    $this->artisan('files:purge')->assertSuccessful();

    expect($forgotten->fresh()->status)->toBe(TranslationStatus::Cancelled)->and($sent->fresh()->status)->toBe(TranslationStatus::AwaitingPayment);
});
