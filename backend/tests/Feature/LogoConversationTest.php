<?php

use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Jobs\TellLogoResult;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Models\Order;
use App\Models\Translation;
use App\Models\WhatsAppMessage;
use App\Services\Logos\LogoDesk;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| "Animar mi logo" in the chat, up to the customer choosing a sample. The worker is played by its routes.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->freezeSecond();
    config([
        'whatsapp.token' => 'token',
        'whatsapp.base_url' => 'https://graph.facebook.com',
        'whatsapp.api_version' => 'v25.0',
        'whatsapp.collect_seconds' => 0,
        'logos.token_hash' => hash('sha256', 'secreto'),
        'services.telegram.token' => 'tg-token',
        'services.telegram.username' => 'avisos_bot',
    ]);
    $this->file = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';
    $this->metaFails = false;
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true]),
        'lookaside.test/*' => fn () => Http::response($this->file),
        'graph.facebook.com/*/media-*' => fn () => Http::response(['url' => 'https://lookaside.test/f', 'mime_type' => 'image/svg+xml', 'file_size' => strlen($this->file)]),
        'graph.facebook.com/*/media' => fn () => $this->metaFails ? Http::response([], 500) : Http::response(['id' => 'uploaded-1']),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);
    $this->gabbana = Business::factory()->create([
        'name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300',
        'telegram_chat_ids' => ['111'], 'offers_logo' => true, 'offers_translation' => true,
    ]);
    Location::factory()->create(['business_id' => $this->gabbana->id]);
});

/**
 * @param  array<string, mixed>|string  $message
 */
function logoCustomerSends(array|string $message): void
{
    $record = WhatsAppMessage::create([
        'business_id' => test()->gabbana->id, 'wa_message_id' => 'wamid.'.fake()->uuid(), 'direction' => 'in', 'type' => 'text', 'status' => 'received',
        'payload' => ['message' => ['from' => '5217441234567', ...(is_string($message) ? ['type' => 'text', 'text' => ['body' => $message]] : $message)], 'contact' => ['profile' => ['name' => 'Ana']]],
    ]);
    app()->call([new ProcessIncomingWhatsAppMessage($record->id), 'handle']);
}

function logoCustomerTaps(string $id): void
{
    logoCustomerSends(['type' => 'interactive', 'interactive' => ['button_reply' => ['id' => $id]]]);
}

function logoCustomerSendsFile(string $type = 'document'): void
{
    logoCustomerSends(['type' => $type, $type => ['id' => 'media-'.fake()->unique()->numberBetween(1, 99999), 'filename' => 'logo.svg']]);
}

/**
 * What the bot sent since the last call: texts, captions, and the ids of buttons and rows.
 */
function logoBotSaid(): string
{
    static $seen = null;
    $seen = $seen === null || $seen['test'] !== test()->name() ? ['test' => test()->name(), 'count' => 0] : $seen;
    $sent = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/messages') && isset($request['type']))->values();
    $new = $sent->slice($seen['count']);
    $seen['count'] = $sent->count();

    return $new->map(fn (array $pair): string => json_encode($pair[0][$pair[0]['type']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("\n");
}

/**
 * The worker takes the next one and reports it.
 *
 * @param  array<string, mixed>  $report
 */
function logoWorkerReports(array $report = ['estado' => 'listo'], bool $video = true): LogoRender
{
    test()->withToken('secreto');
    $id = test()->postJson('/api/logos/siguiente')->assertOk()->assertJsonPath('tipo', 'muestra')->json('id');
    if ($video) {
        test()->call('PUT', "/api/logos/{$id}/video", server: ['HTTP_AUTHORIZATION' => 'Bearer secreto'], content: "\0\0\0\x18ftypisom")->assertNoContent();
    }
    test()->postJson("/api/logos/{$id}/estado", $report)->assertNoContent();

    return LogoRender::find($id);
}

function logoSampled(): LogoRender
{
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');

    return logoWorkerReports();
}

it('takes the logo, sends the sample by itself and holds the one they like', function () {
    logoCustomerSends('Hola');
    expect(logoBotSaid())->toContain('Y animo tu logo.');
    logoCustomerTaps('activities');
    expect(logoBotSaid())->toContain('act:logo')->toContain('Animar mi logo');

    logoCustomerTaps('act:logo');
    expect(logoBotSaid())->toContain('documento')->toContain('tienes permiso')->toContain('$500');
    logoCustomerSendsFile();
    expect(logoBotSaid())->toContain('logo-anim:trazo')->toContain('logo-anim:brillo')
        ->and(Order::count())->toBe(0);

    logoCustomerTaps('logo-anim:piezas');
    expect(logoBotSaid())->toContain('Estoy animando tu logo');
    $render = logoWorkerReports();
    expect(logoBotSaid())->toContain('"id":"uploaded-1"')->toContain('Muestra: Aparece por piezas')->toContain("logo-accept:{$render->id}")
        ->and($render->told_at)->not->toBeNull();

    logoCustomerTaps("logo-accept:{$render->id}");
    $order = LogoOrder::sole();
    expect($order->status)->toBe(LogoOrderStatus::Chosen)
        ->and($order->folio)->toBe("L{$order->id}-4567")
        ->and($order->animation->value)->toBe('piezas')
        ->and($order->paid_at)->toBeNull()
        ->and(logoBotSaid())->toContain($order->folio);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'telegram') && str_contains($request['text'], 'falta que lo paguen') && str_contains($request['text'], '$500') && str_contains($request['text'], '/print/logos'));

    // The button again, once it is held.
    logoCustomerTaps("logo-accept:{$render->id}");
    expect(logoBotSaid())->toContain('Tengo apartado')->and(LogoOrder::count())->toBe(1);
});

it('is off until the shop offers it, and beta testers get it first', function () {
    $this->gabbana->update(['offers_logo' => false]);
    logoCustomerSends('Quiero animar mi logo');
    logoCustomerTaps('activities');
    logoCustomerTaps('act:logo');
    expect(LogoOrder::count())->toBe(0)->and(logoBotSaid())->not->toContain('Animar mi logo')->toContain('ya no está disponible');

    // On the list, but off is off for everybody.
    $tester = $this->gabbana->betaTesters()->create(['name' => 'Eli', 'phone' => '7441234567']);
    logoCustomerSends('Quiero animar mi logo');
    expect(LogoOrder::count())->toBe(0);

    $this->gabbana->update(['offers_logo' => true, 'beta_modules' => [Business::MODULE_LOGO]]);
    $tester->update(['phone' => '7440000000']);
    logoCustomerSends('Quiero animar mi logo');
    logoCustomerTaps('act:logo');
    expect(LogoOrder::count())->toBe(0);

    $tester->update(['phone' => '7441234567']);
    logoCustomerSends('Quiero animar mi logo');
    expect(LogoOrder::sole()->status)->toBe(LogoOrderStatus::AwaitingLogo);
});

it('understands who asks for it in words', function (string $text, bool $asks) {
    logoCustomerSends($text);
    expect(LogoOrder::count())->toBe($asks ? 1 : 0);
})->with([
    ['Animar mi logo', true], ['¿Hacen logos animados?', true], ['Quiero mi logotipo con movimiento', true],
    ['¿Diseñan logos?', false], ['Quiero imprimir mi logo', false], ['Hola', false],
]);

it('does not offer to draw a logo that is not SVG', function () {
    $this->file = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile('image');
    expect(logoBotSaid())->toContain('logo-anim:piezas')->not->toContain('logo-anim:trazo');

    logoCustomerTaps('logo-anim:trazo');
    expect(logoBotSaid())->toContain('no se puede con tu logo')->and(LogoRender::count())->toBe(0);
});

it('says what is wrong with a file that is no logo, and prints again when they want to print', function () {
    logoCustomerTaps('act:logo');
    $this->file = pdfWithColor([0]);
    logoCustomerSendsFile();
    expect(logoBotSaid())->toContain('PNG, SVG, JPG o WebP')->toContain('quiero imprimir')->and(Order::count())->toBe(0);

    logoCustomerSends('Quiero imprimir');
    expect(LogoOrder::sole()->status)->toBe(LogoOrderStatus::Cancelled);
});

it('waits politely, and lets go when they ask for something else', function () {
    logoCustomerTaps('act:logo');
    logoBotSaid();
    logoCustomerSends('Ahorita te lo mando');
    expect(logoBotSaid())->toContain('Aquí espero tu logo')->and(LogoOrder::sole()->status)->toBe(LogoOrderStatus::AwaitingLogo);

    logoCustomerSends('¿Me pueden traducir un manual?');
    expect(LogoOrder::sole()->status)->toBe(LogoOrderStatus::Cancelled)->and(Translation::count())->toBe(1);
});

it('offers another animation when one fails, without counting it', function () {
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    foreach (range(1, 4) as $ignored) {
        logoCustomerTaps('logo-anim:piezas');
        logoBotSaid();
        logoWorkerReports(['estado' => 'error', 'mensaje' => 'La imagen es muy pequeña.'], video: false);
        expect(logoBotSaid())->toContain('La imagen es muy pequeña.')->toContain('logo-anim:caida');
    }
    expect(LogoOrder::sole()->status)->toBe(LogoOrderStatus::Choosing);
});

it('makes three samples a day for each customer', function () {
    logoSampled();
    foreach ([2, 3] as $ignored) {
        logoCustomerTaps('logo-another');
        logoCustomerTaps('logo-anim:caida');
        logoWorkerReports();
    }
    // Starting over does not give more.
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoBotSaid();
    logoCustomerTaps('logo-anim:brillo');
    expect(logoBotSaid())->toContain('Ya te hice 3 muestras hoy')->and(LogoRender::count())->toBe(3);

    $this->travel(25)->hours();
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:brillo');
    expect(LogoRender::count())->toBe(4);
});

it('holds the sample they chose, not the last one', function () {
    $first = logoSampled();
    logoCustomerTaps('logo-another');
    logoCustomerTaps('logo-anim:caida');
    logoWorkerReports();

    logoCustomerTaps("logo-accept:{$first->id}");
    expect(LogoOrder::sole()->animation->value)->toBe('piezas');
});

it('makes only one at a time however many times they tap', function () {
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');
    logoCustomerTaps('logo-anim:caida');
    logoCustomerSends('¿Cómo vas?');

    expect(LogoRender::count())->toBe(1)->and(substr_count(logoBotSaid(), 'Sigo animando'))->toBe(2);
});

it('keeps a sample with warnings for a person, who sends it or says why not', function () {
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');
    logoBotSaid();
    $render = logoWorkerReports(['estado' => 'revisar', 'avisos' => ['El logo es muy pequeño.']]);
    expect(logoBotSaid())->toContain('lo vea una persona')->not->toContain('uploaded-1');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'telegram') && str_contains($request['text'], "Muestra {$render->id}"));
    logoCustomerSends('¿Cómo vas?');
    expect(logoBotSaid())->toContain('Una persona está viendo tu logo');

    $this->artisan('logo:review', ['render' => $render->id])->expectsOutputToContain('muy pequeño')->assertSuccessful();
    $this->artisan('logo:review', ['render' => $render->id, '--send' => true])->assertSuccessful();
    expect(logoBotSaid())->toContain('uploaded-1')->and(LogoOrder::sole()->status)->toBe(LogoOrderStatus::Sampled);
    $this->artisan('logo:review', ['render' => $render->id, '--send' => true])->assertFailed();

    logoCustomerTaps('logo-another');
    logoCustomerTaps('logo-anim:caida');
    $other = logoWorkerReports(['estado' => 'revisar', 'avisos' => ['Raro.']]);
    logoBotSaid();
    $this->artisan('logo:review', ['render' => $other->id, '--reject' => 'El fondo no se puede separar.'])->assertSuccessful();
    expect(logoBotSaid())->toContain('El fondo no se puede separar.')->toContain('logo-anim:piezas');
});

it('sends it with their next message when WhatsApp did not let it go out', function () {
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');
    logoBotSaid();
    $this->travel(25)->hours();
    $render = logoWorkerReports();
    expect(logoBotSaid())->toBe('')->and($render->told_at)->toBeNull();

    logoCustomerSends('Hola');
    expect(logoBotSaid())->toContain('uploaded-1')->and($render->refresh()->told_at)->not->toBeNull();
    logoCustomerSends('Hola');
    expect(logoBotSaid())->not->toContain('uploaded-1');
});

it('tries again when Meta fails', function () {
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');
    $this->metaFails = true;
    Queue::fake();
    $render = logoWorkerReports();
    Queue::assertPushed(TellLogoResult::class, 1);

    $job = (new TellLogoResult($render->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(60);
    expect($render->refresh()->told_at)->toBeNull();

    $this->metaFails = false;
    $job = (new TellLogoResult($render->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertNotReleased();
    expect($render->refresh()->told_at)->not->toBeNull();
});

it('says nothing about a sample they cancelled', function () {
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');
    $this->withToken('secreto');
    $id = $this->postJson('/api/logos/siguiente')->json('id');
    logoCustomerTaps('logo-cancel');
    logoBotSaid();
    $this->postJson("/api/logos/{$id}/estado", ['estado' => 'error', 'mensaje' => 'No.'])->assertNoContent();
    expect(logoBotSaid())->toBe('');

    // Cancelled before the worker took it: it is not made at all.
    logoCustomerTaps('act:logo');
    logoCustomerSendsFile();
    logoCustomerTaps('logo-anim:piezas');
    logoCustomerTaps('logo-cancel');
    $this->postJson('/api/logos/siguiente')->assertNoContent();
});

it('leaves "cancelar" to the print order being asked about', function () {
    logoSampled();
    $customer = Customer::sole();
    Order::factory()->create(['business_id' => $this->gabbana->id, 'customer_id' => $customer->id, 'status' => 'quoting']);
    logoCustomerSends('cancelar');

    expect(LogoOrder::sole()->status)->toBe(LogoOrderStatus::Sampled);
});

it('prints the files sent after a sample, or when the logo never came', function () {
    logoSampled();
    $this->file = pdfWithColor([0]);
    logoCustomerSends(['type' => 'document', 'document' => ['id' => 'media-90001', 'filename' => 'tarea.pdf']]);
    expect(app(LogoDesk::class)->samplesToday(Customer::sole()))->toBe(1)->and(LogoRender::sole()->status)->toBe(LogoRenderStatus::Done);

    logoCustomerTaps('act:logo');
    $this->travel(3)->hours();
    expect(LogoOrder::draftFor(Customer::sole()))->toBeNull();
});
