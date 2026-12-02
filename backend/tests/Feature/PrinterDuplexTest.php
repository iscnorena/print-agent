<?php

use App\Enums\Channel;
use App\Enums\Duplex;
use App\Enums\PrinterStatus;
use App\Enums\PrintJobStatus;
use App\Enums\PrintMode;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| Printers that only print one side (e.g. Epson L3250) never get a "doble cara" job.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->business = onBusiness(Business::factory()->create(['subdomain' => 'gabbana']));
    $this->location = Location::factory()->printMode(PrintMode::Manual)->create(['business_id' => $this->business->id]);
    $this->epson = Printer::factory()->create(['location_id' => $this->location->id, 'name' => 'Epson L3250']);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
});

function onePagePdf(): UploadedFile
{
    return new UploadedFile(base_path('tests/Fixtures/one-page.pdf'), 'tarea.pdf', 'application/pdf', null, true);
}

it('registers printers as one-sided unless --duplex is given', function () {
    $this->artisan('printer:create', ['name' => 'Brother', '--business' => 'gabbana', '--color' => true, '--duplex' => true])->assertSuccessful();
    $this->artisan('printer:create', ['name' => 'Epson 2', '--business' => 'gabbana'])->assertSuccessful();

    expect(Printer::where('name', 'Brother')->sole()->supports_duplex)->toBeTrue()
        ->and(Printer::where('name', 'Epson 2')->sole()->supports_duplex)->toBeFalse()
        ->and($this->epson->fresh()->supports_duplex)->toBeFalse();
});

it('changes the name, color and both sides of a printer', function () {
    $this->artisan('printer:update', ['printer' => $this->epson->id, '--duplex' => 'sí', '--color' => 'no', '--name' => 'Epson mostrador'])
        ->expectsOutputToContain('color no, both sides yes')
        ->assertSuccessful();

    expect($this->epson->fresh())
        ->name->toBe('Epson mostrador')
        ->supports_color->toBeFalse()
        ->supports_duplex->toBeTrue();

    $this->artisan('printer:update', ['printer' => $this->epson->id, '--duplex' => 'quizá'])->assertFailed();
    $this->artisan('printer:update', ['printer' => $this->epson->id])->assertFailed();
    $this->artisan('printer:update', ['printer' => 999])->expectsOutputToContain('Printer not found')->assertFailed();
});

it('does not offer both sides on the customer page when the printer cannot', function () {
    $this->get(route('customer.uploads.create'))
        ->assertOk()
        ->assertDontSee('Doble cara')
        ->assertSee('<input type="hidden" name="duplex" value="simplex">', false);

    $this->epson->update(['supports_duplex' => true]);

    $this->get(route('customer.uploads.create'))->assertSee('Doble cara');
});

it('rejects a both-sides upload from a customer when the printer cannot', function () {
    $this->post(route('customer.uploads.store'), [
        'files' => [onePagePdf()], 'phone' => '744 123 4521', 'copies' => 1, 'duplex' => 'long',
    ])->assertSessionHasErrors(['duplex' => 'Por ahora solo imprimimos a una cara.']);

    expect(PrintJob::count())->toBe(0);
});

it('rejects a both-sides job at the counter on a one-sided printer', function () {
    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.store'), [
            'files' => [onePagePdf()], 'printer_id' => $this->epson->id, 'copies' => 1, 'duplex' => 'long',
        ])
        ->assertSessionHasErrors(['duplex' => 'Esta impresora solo imprime a una cara.']);

    expect(PrintJob::count())->toBe(0);
});

it('tells the counter which printers print both sides', function () {
    Printer::factory()->duplex()->create(['location_id' => $this->location->id, 'name' => 'Brother']);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.index'))
        ->assertOk()
        ->assertSee('data-duplex="0"', false)
        ->assertSee('data-duplex="1"', false);
});

it('marks a waiting customer job as one-sided only and refuses to print it on both sides', function () {
    $job = PrintJob::factory()->create([
        'channel' => Channel::Web, 'location_id' => $this->location->id, 'customer_id' => Customer::factory(),
        'status' => PrintJobStatus::Ready, 'ready_at' => now(), 'folio' => '7-4521',
    ]);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.index'))
        ->assertSee('data-can-duplex="0"', false);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.queue', $job), ['copies' => 1, 'duplex' => 'long'])
        ->assertSessionHasErrors(['duplex' => 'Esta impresora solo imprime a una cara.'], null, 'queue');

    expect($job->fresh()->status)->toBe(PrintJobStatus::Ready);
});

it('reprints a both-sides job on one side when only a one-sided printer is left', function () {
    $brother = Printer::factory()->duplex()->create(['location_id' => $this->location->id, 'name' => 'Brother']);
    $job = PrintJob::factory()->queuedOn($brother)->create([
        'channel' => Channel::Web, 'duplex' => Duplex::Long, 'status' => PrintJobStatus::Printed, 'printed_at' => now(), 'folio' => '8',
    ]);
    Storage::disk('local')->put($job->pdf_path, 'pdf');
    $brother->update(['status' => PrinterStatus::Disabled]);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.reprint', $job), ['reason' => 'jam'])
        ->assertSessionHas('status', 'Folio #8 enviado otra vez a Epson L3250, sin cobrar.');

    expect(PrintJob::where('reprint_of_id', $job->id)->sole())
        ->printer_id->toBe($this->epson->id)
        ->duplex->toBe(Duplex::Simplex);
});
