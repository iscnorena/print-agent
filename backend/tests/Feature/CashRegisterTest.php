<?php

use App\Enums\BusinessPlan;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\Cashier;
use App\Models\CashShift;
use App\Models\Location;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Cash\CashRegister;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/*
| Quick sales: a shop's cashier sends each sale to the bot from her WhatsApp,
| and the shop gets the close by Telegram.
*/

beforeEach(function () {
    // A Wednesday at 9 am; the shops open 9 to 6.
    $this->travelTo(Carbon::parse('2026-12-09 09:02', 'America/Mexico_City'));
    config([
        'whatsapp.token' => 'token',
        'whatsapp.base_url' => 'https://graph.facebook.com',
        'whatsapp.api_version' => 'v25.0',
        'services.telegram.token' => 'tg-token',
        'services.telegram.username' => 'avisos_bot',
    ]);
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true]),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);

    $this->host = Business::factory()->create(['name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'telegram_chat_ids' => ['111']]);
    Location::factory()->create(['business_id' => $this->host->id]);
    $this->cashier = Cashier::create(['business_id' => $this->host->id, 'name' => 'Sahori', 'phone' => '7441112233']);
});

/**
 * The cashier writes to the bot's number; returns the bot's answer.
 */
function cashierWrites(string $text, string $from = '5217441112233'): string
{
    $payload = whatsAppWebhook('100200300', [['type' => 'text', 'text' => ['body' => $text]]], $from)['entry'][0]['changes'][0]['value'];
    $record = WhatsAppMessage::create([
        'business_id' => test()->host->id,
        'wa_message_id' => $payload['messages'][0]['id'],
        'direction' => 'in',
        'type' => 'text',
        'status' => 'received',
        'payload' => ['message' => $payload['messages'][0], 'contact' => $payload['contacts'][0]],
    ]);
    ProcessIncomingWhatsAppMessage::dispatchSync($record->id);

    return lastBotText();
}

function lastBotText(): string
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/messages') && ($request['type'] ?? null) === 'text')
        ->map(fn (Request $request): string => $request['text']['body'])
        ->last() ?? '';
}

/**
 * @return list<string>
 */
function cashTelegrams(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))
        ->map(fn (Request $request): string => $request['text'])
        ->values()
        ->all();
}

it('runs a shift without ever telling the cashier the totals, and sends the close by Telegram', function () {
    expect(cashierWrites('Abrir caja con $250 pesos'))->toBe('Caja abierta a las 9:02 am con $250. Mándame cada venta, por ejemplo: 23 o 150 engargolado. Al terminar escribe: corte')
        ->and(cashierWrites('23'))->toBe('✓ $23')
        ->and(cashierWrites('10 copias'))->toBe('✓ $10 · copias')
        ->and(cashierWrites('25'))->toBe('✓ $25')
        ->and(cashierWrites('150 engargolado'))->toBe('✓ $150 · engargolado')
        ->and(cashierWrites('42'))->toBe('✓ $42');

    $this->travelTo(Carbon::parse('2026-12-09 13:05', 'America/Mexico_City'));
    expect(cashierWrites('corte'))->toStartWith('Cuenta el dinero que queda en la caja')
        ->and(cashierWrites('pago 150'))->toStartWith("✓ Pago \$150\n\nSigo esperando cuánto hay")
        ->and(cashierWrites('contado 350'))->toBe('Turno cerrado: contaste $350. Gracias, Sahori. Si te equivocaste de cantidad, escribe: corregir');

    $shift = CashShift::with('entries')->sole();
    expect($shift)->opening_amount->toBe(250.0)->counted_amount->toBe(350.0)
        ->and($shift->netSales())->toBe(250.0)
        ->and($shift->expected())->toBe(350.0)
        ->and($shift->difference())->toBe(0.0)
        ->and(cashTelegrams())->toBe([implode("\n", [
            'Corte de caja · Sahori',
            'Papelería Gabbana · miércoles 9 de diciembre, 9:02 am a 1:05 pm',
            '',
            'Caja inicial: $250',
            'Ventas: 5 ventas, $250',
            'Pago: −$150',
            '',
            'Debía haber: $350',
            'Contado: $350',
            '✅ Cuadra exacto',
        ])]);

    // Nothing the bot told her had a total in it.
    $texts = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_ends_with($r->url(), '/messages') && ($r['type'] ?? null) === 'text')->map(fn ($r) => $r['text']['body'])->implode("\n");
    expect($texts)->not->toContain('$500')->not->toContain('Llevas');
});

it('takes the amount after "corte" as the count, not as a sale', function (string $corte, string $count) {
    cashierWrites('Abrir caja 251');
    cashierWrites('$295 copias');
    expect(cashierWrites($corte))->toStartWith('Cuenta el dinero')
        ->and(cashierWrites($count))->toStartWith('Turno cerrado: contaste $546.');

    $shift = CashShift::with('entries')->sole();
    expect($shift->isOpen())->toBeFalse()
        ->and($shift->entries)->toHaveCount(1)
        ->and($shift->difference())->toBe(0.0)
        ->and(cashTelegrams()[0])->toEndWith('✅ Cuadra exacto');
})->with([['Corte', '$546'], ['Cortar', '546'], ['corte de caja', 'hay 546 pesos'], ['Cerrar la caja', 'Conté 546'], ['cerrar turno', '546 en la caja']]);

it('goes on selling while the drawer is counted, and after "seguir"', function () {
    cashierWrites('abrir caja 100');
    cashierWrites('corte');
    expect(cashierWrites('20 copias'))->toStartWith("✓ \$20 · copias\n\nSigo esperando")
        ->and(cashierWrites('seguir'))->toStartWith('Tu caja sigue abierta')
        ->and(cashierWrites('30'))->toBe('✓ $30');
    cashierWrites('corte');
    cashierWrites('150');
    expect(CashShift::sole())->counted_amount->toBe(150.0)->and(CashShift::sole()->difference())->toBe(0.0);
});

it('corrects a wrong count for half an hour, and the shop knows', function () {
    cashierWrites('abrir caja 100');
    cashierWrites('corte');
    cashierWrites('10');
    expect(cashierWrites('Corregir'))->toStartWith('Cuenta el dinero')
        ->and(cashTelegrams()[1])->toBe('Sahori va a corregir el conteo de su corte. Había puesto $10.')
        ->and(cashierWrites('100'))->toStartWith('Turno cerrado: contaste $100.')
        ->and(CashShift::sole()->difference())->toBe(0.0);

    $this->travel(31)->minutes();
    expect(cashierWrites('corregir'))->toContain('abrir caja 250')->and(CashShift::sole()->isOpen())->toBeFalse();
});

it('takes payments with a note and refunds, and tells the shop when money is missing', function () {
    cashierWrites('abrir caja 250');
    cashierWrites('$1,200 renta de laptop');
    expect(cashierWrites('Pago 80 bolsas'))->toBe('✓ Pago $80 · bolsas')
        ->and(cashierWrites('pago 200 taxi'))->toBe('✓ Pago $200 · taxi')
        ->and(cashierWrites('devolución 30 copias mal'))->toBe('✓ Devolución $30 · copias mal');
    cashierWrites('contado 1135');

    // 250 + 1200 − 30 − 80 − 200 = 1140
    expect(CashShift::sole()->expected())->toBe(1140.0)
        ->and(cashTelegrams()[0])->toContain("Devoluciones: −\$30\nPago: −\$80 (bolsas)\nPago: −\$200 (taxi)")
        ->and(cashTelegrams()[0])->toEndWith("Debía haber: \$1,140\nContado: \$1,135\n❗ Faltan \$5");
});

it('erases only the last sale, right after sending it', function () {
    cashierWrites('abrir caja 100');
    cashierWrites('23');
    cashierWrites('150');

    expect(cashierWrites('borrar'))->toBe('Borré la venta de $150.')
        ->and(cashierWrites('borrar'))->toBe('Solo puedo borrar la última venta que mandaste, justo después de mandarla.');

    cashierWrites('pago 10');
    expect(cashierWrites('borrar última venta'))->toBe('Solo puedo borrar la última venta que mandaste, justo después de mandarla.');

    cashierWrites('contado 113');
    expect(CashShift::sole()->expected())->toBe(113.0)
        ->and(cashTelegrams()[0])->toContain('Borradas: 1 venta, $150');
});

it('asks to open the drawer first, and does not open it twice', function () {
    expect(cashierWrites('23'))->toBe('Primero abre la caja, por ejemplo: abrir caja 250')
        ->and(cashierWrites('corte'))->toBe('Primero abre la caja, por ejemplo: abrir caja 250')
        ->and(cashierWrites('abrir caja'))->toBe('Escríbeme con cuánto abres, por ejemplo: abrir caja 250')
        ->and(cashierWrites('hola'))->toStartWith("Hola, Sahori. Soy la caja de Papelería Gabbana. Para empezar escribe: abrir caja 250\n\n• Cada venta");

    cashierWrites('abrir caja 250');
    expect(cashierWrites('abrir caja 300'))->toBe('Ya tienes la caja abierta desde las 9:02 am. Mándame las ventas; al terminar escribe: corte')
        ->and(CashShift::count())->toBe(1);
});

it('leaves customers alone: their numbers still order prints', function () {
    expect(cashierWrites('23', '5217449998877'))->not->toStartWith('✓')
        ->and(CashShift::count())->toBe(0)
        ->and(Order::count())->toBe(0);
});

it('serves the cashiers of an Apoyo shop through the host\'s number', function () {
    $shop = Business::factory()->create(['name' => 'Papelería Lupita', 'subdomain' => 'lupita', 'plan' => BusinessPlan::Support, 'host_business_id' => $this->host->id, 'telegram_chat_ids' => ['555']]);
    Cashier::create(['business_id' => $shop->id, 'name' => 'Lupe', 'phone' => '7445556677']);

    cashierWrites('abrir caja 100', '5217445556677');
    cashierWrites('50', '5217445556677');
    cashierWrites('contado 150', '5217445556677');

    expect(CashShift::sole()->business_id)->toBe($shop->id);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === '555' && str_contains($request['text'], 'Papelería Lupita'));
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === '111');
});

it('reminds at closing time once, and closes a shift left open when the day ends', function () {
    cashierWrites('abrir caja 250');
    cashierWrites('80');

    $this->travelTo(Carbon::parse('2026-12-09 17:30', 'America/Mexico_City'));
    $this->artisan('cash:watch')->assertSuccessful();
    expect(lastBotText())->not->toContain('hora de cierre');

    $this->travelTo(Carbon::parse('2026-12-09 18:05', 'America/Mexico_City'));
    $this->artisan('cash:watch')->assertSuccessful();
    $this->artisan('cash:watch')->assertSuccessful();
    expect(lastBotText())->toBe('Sahori, ya es hora de cierre. No olvides tu corte: escribe corte.')
        ->and(Http::recorded()->filter(fn ($pair) => str_contains((string) ($pair[0]['text']['body'] ?? ''), 'hora de cierre'))->count())->toBe(1);

    $this->travelTo(Carbon::parse('2026-12-10 00:10', 'America/Mexico_City'));
    $this->artisan('cash:watch')->assertSuccessful();

    $shift = CashShift::sole();
    expect($shift->closed_without_count)->toBeTrue()
        ->and(CashRegister::local($shift->closed_at)->format('Y-m-d H:i'))->toBe('2026-12-09 23:59')
        ->and(cashTelegrams()[0])->toStartWith("⚠️ Turno sin corte · Sahori\nPapelería Gabbana · miércoles 9 de diciembre, 9:02 am, sin cerrar")
        ->and(cashTelegrams()[0])->toEndWith("Debía haber: \$330\nNo hizo corte: el sistema cerró el turno al terminar el día.");

    // A new day starts clean.
    expect(cashierWrites('abrir caja 200'))->toStartWith('Caja abierta');
});

describe('the counter\'s Caja tab', function () {
    beforeEach(function () {
        onBusiness($this->host);
        $this->operator = User::factory()->create(['business_id' => $this->host->id]);
    });

    it('shows each shift as a ticket with its result', function () {
        cashierWrites('abrir caja 250');
        cashierWrites('100 engargolado');
        cashierWrites('borrar');
        cashierWrites('60');
        cashierWrites('pago 150 Sahori');
        cashierWrites('contado 155');

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.cash'))
            ->assertOk()
            ->assertSee('Sahori')
            ->assertSee('Pago · Sahori')
            ->assertSee('Faltan $5')
            ->assertSee('1 borrada')
            ->assertSee('engargolado (borrada)')
            ->assertSee('744 111 2233');
    });

    it('adds, edits and removes cashiers, one shop per number', function () {
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.cash.cashiers.store'), ['name' => 'Karla', 'phone' => '744 222 3344'])
            ->assertRedirect(route('operator.print-jobs.cash'));
        $karla = Cashier::firstWhere('name', 'Karla');
        expect($karla)->phone->toBe('7442223344')->business_id->toBe($this->host->id);

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.cash.cashiers.store'), ['name' => 'Otra', 'phone' => '7441112233'])
            ->assertSessionHasErrors(['phone'], null, 'cashier');
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.cash.cashiers.store'), ['name' => 'Otra', 'phone' => '12345'])
            ->assertSessionHasErrors(['phone'], null, 'cashier');

        $this->actingAs($this->operator)
            ->put(route('operator.print-jobs.cash.cashiers.update', $karla), ['name' => 'Karla R.', 'phone' => '7442223345'])
            ->assertRedirect();
        expect($karla->fresh())->name->toBe('Karla R.')->phone->toBe('7442223345');

        cashierWrites('abrir caja 100');
        $this->actingAs($this->operator)->delete(route('operator.print-jobs.cash.cashiers.destroy', $this->cashier))->assertRedirect();
        expect(Cashier::find($this->cashier->id))->toBeNull()
            ->and(CashShift::sole())->cashier_id->toBeNull()->cashier_name->toBe('Sahori')->closed_without_count->toBeTrue();
    });

    it('never shows or edits another shop\'s cashiers', function () {
        $other = Business::factory()->create(['subdomain' => 'otra']);
        $theirs = Cashier::create(['business_id' => $other->id, 'name' => 'Ajena', 'phone' => '7449990000']);

        $this->actingAs($this->operator)->get(route('operator.print-jobs.cash'))->assertDontSee('Ajena');
        $this->actingAs($this->operator)->put(route('operator.print-jobs.cash.cashiers.update', $theirs), ['name' => 'X', 'phone' => '7449990000'])->assertNotFound();
        $this->actingAs($this->operator)->delete(route('operator.print-jobs.cash.cashiers.destroy', $theirs))->assertNotFound();
    });
});
