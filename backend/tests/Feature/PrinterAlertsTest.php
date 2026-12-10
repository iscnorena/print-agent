<?php

use App\Enums\PrinterProblem;
use App\Enums\PrintJobStatus;
use App\Jobs\NotifyPrintFailed;
use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Alerts\PrinterWatch;
use App\Services\Alerts\TelegramClient;
use App\Services\Alerts\TelegramLinker;
use App\Services\PrintJobService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['services.telegram.token' => 'TOKEN', 'services.telegram.username' => 'AvisosBot', 'printing.display_timezone' => 'America/Mexico_City']);
    $this->updates = [];
    Http::fake([
        'api.telegram.org/botTOKEN/getUpdates' => fn () => Http::response(['ok' => true, 'result' => $this->updates]),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []]),
    ]);
    // Noon in Acapulco: within the default alert hours.
    $this->travelTo(now()->setTimezone('America/Mexico_City')->setTime(12, 0)->utc());
    $this->business = onBusiness(Business::factory()->create(['name' => 'Papelería Gabbana', 'telegram_chat_ids' => ['111']]));
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->withToken('pa_epson')->create(['location_id' => $this->location->id, 'name' => 'Epson L3250', 'last_seen_at' => now()]);
    $this->watch = fn () => $this->artisan('printers:watch')->assertSuccessful();
});

/**
 * Telegram messages sent, as [chat, text].
 *
 * @return list<array{string, string}>
 */
function telegramSent(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))
        ->map(fn (Request $request): array => [(string) $request['chat_id'], $request['text']])
        ->values()
        ->all();
}

it('stores what the agent says about its printer', function () {
    $this->withToken('pa_epson')->postJson(route('agent.heartbeat'), ['printer_state' => 'no_paper', 'printer_detail' => 'sin papel'])->assertOk();

    expect($this->printer->fresh())->printer_state->toBe('no_paper')
        ->and(PrinterWatch::problem($this->printer->fresh()))->toBe(PrinterProblem::NoPaper);
});

it('warns once when the computer stops answering for a while, and once when it is back', function () {
    $this->travel(3)->minutes(); // no heartbeat since: offline
    ($this->watch)();
    expect(telegramSent())->toBe([]); // just noticed: wait to be sure

    $this->travel(2)->minutes();
    ($this->watch)();
    ($this->watch)();
    expect(telegramSent())->toHaveCount(1)
        ->and(telegramSent()[0])->toBe(['111', '⚠️ Papelería Gabbana: '.PrinterProblem::AgentOffline->message('Epson L3250')]);

    $this->printer->forceFill(['last_seen_at' => now()])->save();
    ($this->watch)();
    expect(telegramSent())->toHaveCount(2)->and(telegramSent()[1][1])->toBe('✅ Papelería Gabbana: la Epson L3250 ya funciona otra vez.');
});

it('says nothing about a blip shorter than two minutes', function () {
    $this->printer->forceFill(['printer_state' => 'offline'])->save();
    ($this->watch)();
    $this->travel(1)->minutes();
    $this->printer->forceFill(['printer_state' => 'ok', 'last_seen_at' => now()])->save();
    ($this->watch)();
    $this->travel(5)->minutes();
    $this->printer->forceFill(['last_seen_at' => now()])->save();
    ($this->watch)();

    expect(telegramSent())->toBe([]);
});

it('waits for the shop to open, and keeps a night recovery quiet', function () {
    $this->travelTo(now()->setTimezone('America/Mexico_City')->setTime(23, 0)->utc());
    $this->printer->forceFill(['printer_state' => 'no_paper', 'last_seen_at' => now()])->save();
    ($this->watch)();
    $this->travel(10)->minutes();
    $this->printer->forceFill(['last_seen_at' => now()])->save();
    ($this->watch)();
    expect(telegramSent())->toBe([]);

    $this->travelTo(now()->setTimezone('America/Mexico_City')->addDay()->setTime(9, 1)->utc());
    $this->printer->forceFill(['last_seen_at' => now()])->save();
    ($this->watch)();
    expect(telegramSent())->toHaveCount(1)->and(telegramSent()[0][1])->toContain('se quedó sin papel');

    $this->travelTo(now()->setTimezone('America/Mexico_City')->setTime(19, 0)->utc());
    $this->printer->forceFill(['printer_state' => 'ok', 'last_seen_at' => now()])->save();
    ($this->watch)();
    expect(telegramSent())->toHaveCount(1)->and($this->printer->fresh()->notified_problem)->toBeNull();
});

it('notices jobs stuck in the queue and says how many wait', function () {
    PrintJob::factory()->queuedOn($this->printer)->count(2)->create(['queued_at' => now()->subMinutes(6)]);
    ($this->watch)();
    $this->travel(3)->minutes();
    $this->printer->forceFill(['last_seen_at' => now()])->save();
    ($this->watch)();

    expect(telegramSent()[0][1])->toBe('⚠️ Papelería Gabbana: La Epson L3250 tiene trabajos en cola que no salen. Hay 2 trabajos esperando.');
});

it('tells the phones when a job fails, at any hour', function () {
    Queue::fake([NotifyPrintFailed::class]);
    $job = PrintJob::factory()->queuedOn($this->printer)->create(['folio' => '9-1234', 'original_name' => 'tarea.pdf']);
    $service = app(PrintJobService::class);
    $service->transition($job, PrintJobStatus::Printing);
    $service->transition($job, PrintJobStatus::Failed, 'Sin papel');
    Queue::assertPushed(NotifyPrintFailed::class);

    (new NotifyPrintFailed($job->id))->handle(app(PrinterWatch::class));
    expect(telegramSent())->toBe([['111', '❌ Papelería Gabbana: no se imprimió el folio #9-1234 (tarea.pdf): Sin papel']]);
});

it('links a phone with the counter\'s link and unlinks it with /stop', function () {
    $operator = User::factory()->create(['business_id' => $this->business->id]);
    $page = $this->actingAs($operator)->get(route('operator.print-jobs.index'))->assertOk()->assertSee('Conectar mi Telegram');
    $code = $this->business->fresh()->telegram_link_code;
    $page->assertSee("https://t.me/AvisosBot?start={$code}", false);

    $this->updates = [
        ['update_id' => 10, 'message' => ['chat' => ['id' => 222], 'text' => "/start {$code}"]],
        ['update_id' => 11, 'message' => ['chat' => ['id' => 333], 'text' => '/start CodigoQueNoExiste1']],
    ];
    ($this->watch)();
    expect($this->business->fresh()->telegram_chat_ids)->toBe(['111', '222'])
        ->and(telegramSent()[0])->toBe(['222', 'Listo. Te avisaré aquí cuando una impresora de Papelería Gabbana deje de funcionar y cuando vuelva, en el horario de la papelería (lunes a domingo de 9 am a 6 pm). Escribe /stop para dejar de recibir avisos.'])
        ->and(telegramSent()[1][1])->toContain('Ese enlace ya no sirve')
        ->and(Cache::get('telegram-updates-offset'))->toBe(12);

    $this->updates = [['update_id' => 12, 'message' => ['chat' => ['id' => 111], 'text' => '/stop']]];
    ($this->watch)();
    expect($this->business->fresh()->telegram_chat_ids)->toBe(['222']);

    $this->post(route('operator.print-jobs.telegram-off'))->assertRedirect(route('operator.print-jobs.index'));
    expect($this->business->fresh())->telegram_chat_ids->toBeNull()->telegram_link_code->toBeNull();
});

it('shows a red banner at the counter while a printer cannot print', function () {
    $operator = User::factory()->create(['business_id' => $this->business->id]);
    $this->printer->forceFill(['printer_state' => 'jammed'])->save();

    $alerts = $this->actingAs($operator)->getJson(route('operator.print-jobs.list'))->json('alerts');
    expect($alerts)->toContain('La Epson L3250 tiene papel atorado.')->toContain('data-alert-key="'.$this->printer->id.':jammed"');

    $this->printer->forceFill(['printer_state' => 'ok'])->save();
    expect(trim($this->getJson(route('operator.print-jobs.list'))->json('alerts')))->toBe('');
});

it('stays quiet without a bot or for a printer never installed', function () {
    config(['services.telegram.token' => null]);
    $this->printer->forceFill(['last_seen_at' => null])->save();
    $this->travel(10)->minutes();
    ($this->watch)();

    expect(PrinterWatch::problem($this->printer->fresh()))->toBeNull()->and(Http::recorded())->toHaveCount(0);
});

it('keeps the bot token out of the log when Telegram cannot be reached', function () {
    Http::fake(['api.telegram.org/*' => fn () => throw new ConnectionException('cURL error 28: Connection timed out for https://api.telegram.org/botTOKEN/getUpdates')]);
    Log::spy();

    app(TelegramLinker::class)->poll();
    app(TelegramClient::class)->send('111', 'hola');

    Log::shouldHaveReceived('warning')->twice()->withArgs(
        fn (string $message, array $context): bool => ! str_contains($context['error'], 'TOKEN') && str_contains($context['error'], 'bot[token]/')
    );
});
