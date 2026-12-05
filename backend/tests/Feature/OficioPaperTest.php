<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\PageClass;
use App\Enums\Paper;
use App\Enums\PaperSize;
use App\Enums\PrinterStatus;
use App\Enums\PrintJobStatus;
use App\Enums\PrintMode;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Bot\OrderConversation;
use App\Services\Orders\OrderPricer;
use App\Services\Orders\OrderQuote;
use App\Services\PrintJobService;
use Illuminate\Support\Facades\Storage;

const LOAD_OFICIO = 'Pon papel oficio en la impresora y marca la casilla antes de imprimir.';

beforeEach(function () {
    Storage::fake('local');
    $this->business = onBusiness(Business::factory()->create());
    $this->location = Location::factory()->printMode(PrintMode::Manual)->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->withToken('pa_epson')->create(['location_id' => $this->location->id, 'name' => 'Epson', 'papers' => ['letter', 'oficio']]);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
    $this->oficio = fn (): PrintJob => tap(PrintJob::factory()->status(PrintJobStatus::Ready)->create([
        'location_id' => $this->location->id, 'customer_id' => Customer::factory()->create(['business_id' => $this->business->id])->id,
        'folio' => '7-4521', 'page_size' => PaperSize::Oficio, 'total_pages' => 1,
    ]), fn (PrintJob $job) => Storage::disk('local')->put($job->pdf_path, '%PDF-oficio'));
    $this->queueIt = fn (PrintJob $job, array $options = []) => $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.queue', $job), ['copies' => 1, 'duplex' => 'simplex', ...$options]);
});

/**
 * A WhatsApp order waiting at the counter, with one job per file size.
 *
 * @param  list<?PaperSize>  $sizes
 */
function orderOfSizes(array $sizes): Order
{
    $order = Order::factory()->create([
        'business_id' => test()->business->id, 'location_id' => test()->location->id,
        'customer_id' => Customer::factory()->create(['business_id' => test()->business->id])->id,
        'status' => OrderStatus::Confirmed, 'color' => false, 'copies' => 1, 'total' => count($sizes), 'confirmed_at' => now(),
    ]);
    $order->update(['folio' => "{$order->id}-1"]);
    foreach ($sizes as $i => $size) {
        $path = $order->storageDir()."/{$i}.pdf";
        Storage::disk('local')->put($path, '%PDF-x');
        $order->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => "{$i}.pdf", 'mime' => 'application/pdf', 'size_bytes' => 1, 'path' => $path, 'pages' => 1, 'page_color_areas' => [0], 'page_size' => $size]);
        app(PrintJobService::class)->submitForOrder($order, $path, "{$i}.pdf", 1, null, false, 1, $size);
    }

    return $order->fresh();
}

it('learns from the agent which papers it can switch to', function () {
    $this->withToken('pa_epson')->postJson(route('agent.heartbeat'))->assertOk();
    expect($this->printer->fresh()->supportsOficio())->toBeFalse(); // an older agent

    $this->withToken('pa_epson')->postJson(route('agent.heartbeat'), ['papers' => ['letter', 'oficio', 'tabloid']])->assertOk();
    expect($this->printer->fresh()->papers)->toBe(['letter', 'oficio']);
});

it('tells the customer they choose the paper when they pick it up', function () {
    $this->followingRedirects()
        ->post(route('customer.uploads.store'), ['files' => [uploadOf(pdfOfSizes([[215.9, 340]]), 'contrato.pdf')], 'phone' => '7441234521', 'copies' => 1, 'duplex' => 'simplex'])
        ->assertSee('Tu archivo es tamaño oficio: el precio es en papel oficio')
        ->assertSee('archivo tamaño oficio');
    expect(PrintJob::sole())->page_size->toBe(PaperSize::Oficio)->paper->toBe(Paper::Letter);

    $order = orderOfSizes([PaperSize::Oficio]);
    expect(OrderConversation::quoteText($order, new OrderQuote([], 1, 1)))->toContain('Mandaste un archivo tamaño oficio');
});

it('prints on oficio only after the operator says the paper is loaded', function () {
    $job = ($this->oficio)();

    ($this->queueIt)($job, ['paper' => 'oficio'])->assertSessionHasErrorsIn('queue', ['paper_loaded' => LOAD_OFICIO]);
    expect($job->fresh()->status)->toBe(PrintJobStatus::Ready);

    ($this->queueIt)($job, ['paper' => 'oficio', 'paper_loaded' => '1'])
        ->assertSessionHas('status', fn (string $status) => str_ends_with($status, 'Cuando termine, regresa el papel carta a la impresora.'));

    expect($job->fresh())->status->toBe(PrintJobStatus::Queued)->paper->toBe(Paper::Oficio)->optionsSummary()->toContain('papel oficio');
    $this->withToken('pa_epson')->getJson(route('agent.jobs.next'))->assertOk()->assertJsonPath('data.paper', 'oficio');
});

it('prints an oficio file on letter without asking for paper', function () {
    $job = ($this->oficio)();

    ($this->queueIt)($job, ['paper' => 'letter'])->assertSessionHas('status', fn (string $status) => ! str_contains($status, 'regresa'));

    expect($job->fresh())->status->toBe(PrintJobStatus::Queued)->paper->toBe(Paper::Letter)->optionsSummary()->toContain('oficio en hoja carta');
});

it('refuses oficio paper when the agent cannot switch, or the file is not oficio', function (array $printer, ?PaperSize $size, string $message) {
    $this->printer->forceFill($printer)->save();
    $job = ($this->oficio)();
    $job->update(['page_size' => $size]);

    ($this->queueIt)($job, ['paper' => 'oficio', 'paper_loaded' => '1'])->assertSessionHasErrorsIn('queue', ['paper' => $message]);

    expect($job->fresh()->status)->toBe(PrintJobStatus::Ready);
})->with([
    'old agent' => [['papers' => null], PaperSize::Oficio, 'El agente de esta impresora todavía no cambia a papel oficio; hay que actualizarlo.'],
    'letter file' => [['papers' => ['letter', 'oficio']], null, 'Solo los archivos tamaño oficio se imprimen en papel oficio.'],
]);

it('asks for the paper instead of printing when the counter uploads an oficio file', function () {
    $this->actingAs($this->operator)->post(route('operator.print-jobs.store'), [
        'files' => [uploadOf(pdfOfSizes([[215.9, 340]]), 'contrato.pdf')], 'printer_id' => $this->printer->id, 'copies' => 2, 'duplex' => 'simplex',
    ])->assertRedirect(route('operator.print-jobs.index'))->assertSessionHas('open_job', PrintJob::sole()->id);

    expect(PrintJob::sole())->status->toBe(PrintJobStatus::Ready)->printer_id->toBe($this->printer->id)->copies->toBe(2);
    $this->get(route('operator.print-jobs.index'))->assertSee('Pon papel oficio en la impresora')->assertSee('data-oficio="choose"', false);
});

it('prints a WhatsApp order on oficio when all of it is that size', function () {
    $order = orderOfSizes([PaperSize::Oficio, PaperSize::Oficio]);
    $charge = fn (array $options) => $this->actingAs($this->operator)->post(route('operator.orders.charge', $order), ['amount' => '2', ...$options]);

    $charge(['paper' => 'oficio'])->assertSessionHasErrorsIn('queue', ['paper_loaded' => LOAD_OFICIO]);
    $charge(['paper' => 'oficio', 'paper_loaded' => '1'])->assertSessionHas('status');

    expect($order->printJobs()->pluck('paper')->all())->toBe([Paper::Oficio, Paper::Oficio])
        ->and($order->fresh()->optionsSummary())->toContain('papel oficio');
});

it('prints a WhatsApp order that mixes sizes on letter', function () {
    $order = orderOfSizes([PaperSize::Oficio, null]);
    $this->actingAs($this->operator);

    $this->get(route('operator.print-jobs.index'))->assertSee('data-oficio="mixed"', false);
    $this->post(route('operator.orders.charge', $order), ['amount' => '2', 'paper' => 'oficio', 'paper_loaded' => '1'])->assertSessionHasErrorsIn('queue', ['paper']);
    $this->post(route('operator.orders.charge', $order), ['amount' => '2', 'paper' => 'letter'])->assertSessionHas('status');

    expect($order->printJobs()->pluck('paper')->unique()->all())->toBe([Paper::Letter]);
});

it('asks for oficio paper again before reprinting', function () {
    $job = ($this->oficio)();
    $job->forceFill(['status' => PrintJobStatus::Printed, 'paper' => Paper::Oficio, 'printer_id' => $this->printer->id])->save();
    $this->actingAs($this->operator);

    $this->post(route('operator.print-jobs.reprint', $job), ['reason' => 'jam'])->assertSessionHasErrorsIn('queue', ['paper_loaded' => LOAD_OFICIO]);
    $this->post(route('operator.print-jobs.reprint', $job), ['reason' => 'jam', 'paper_loaded' => '1'])->assertSessionHas('status');

    expect(PrintJob::where('reprint_of_id', $job->id)->sole()->paper)->toBe(Paper::Oficio);

    // On a printer whose agent cannot switch paper, the reprint goes on letter.
    $this->printer->update(['status' => PrinterStatus::Disabled]);
    Printer::factory()->create(['location_id' => $this->location->id]);
    $this->post(route('operator.print-jobs.reprint', $job), ['reason' => 'jam', 'paper_loaded' => '1']);
    expect(PrintJob::where('reprint_of_id', $job->id)->latest('id')->first()->paper)->toBe(Paper::Letter);
});

it('charges a side on oficio paper one peso more than on letter', function () {
    $this->business->update(['price_bw' => 1, 'price_color_half' => 5, 'price_color_full' => 7, 'price_oficio_extra' => 1]);
    $job = ($this->oficio)();
    $job->update(['page_color_areas' => [0.0], 'copies' => 2]);

    // Waiting at the counter it is priced on oficio paper: $2 a side.
    expect($job->fresh()->quote())->toBe(4.0);

    // Printed on letter it is a letter page again.
    ($this->queueIt)($job, ['paper' => 'letter', 'copies' => 2]);
    expect((float) $job->fresh()->price)->toBe(2.0)->and($job->fresh()->paper)->toBe(Paper::Letter);

    // Color sides: $6 up to half a page, $8 above.
    expect($this->business->pagePrice(PageClass::ColorHalf, true))->toBe(6.0)
        ->and($this->business->pagePrice(PageClass::ColorFull, true))->toBe(8.0);
});

it('prices an all-oficio order on oficio paper, and a mixed one on letter', function () {
    $this->business->update(['price_bw' => 1, 'price_oficio_extra' => 1]);
    $pricer = app(OrderPricer::class);

    $oficio = orderOfSizes([PaperSize::Oficio, PaperSize::Oficio]);
    expect($pricer->quote($oficio)->total())->toBe(4.0)
        ->and($oficio->oficioSurcharge())->toBe(2.0);

    $mixed = orderOfSizes([PaperSize::Oficio, null]);
    expect($pricer->quote($mixed)->total())->toBe(2.0)
        ->and($mixed->oficioSurcharge())->toBe(0.0);
});
