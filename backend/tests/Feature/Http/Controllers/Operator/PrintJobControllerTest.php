<?php

use App\Enums\Channel;
use App\Enums\Duplex;
use App\Enums\PrinterStatus;
use App\Enums\PrintJobStatus;
use App\Enums\ReprintReason;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

function pdfUpload(string $name = 'tarea.pdf'): UploadedFile
{
    return new UploadedFile(base_path('tests/Fixtures/one-page.pdf'), $name, 'application/pdf', null, true);
}

beforeEach(function () {
    Storage::fake('local');
    $this->business = onBusiness(Business::factory()->create());
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->duplex()->create(['location_id' => $this->location->id, 'name' => 'Brother casa']);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
});

it('sends guests to the login page', function (string $method, string $route) {
    $this->call($method, route($route))->assertRedirect(route('login'));
})->with([
    'index' => ['GET', 'operator.print-jobs.index'],
    'list' => ['GET', 'operator.print-jobs.list'],
    'store' => ['POST', 'operator.print-jobs.store'],
    'qr' => ['GET', 'operator.print-jobs.qr'],
]);

it('logs out an operator of another business and asks for another account', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('operator.print-jobs.index'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Esta cuenta no tiene acceso a este negocio. Entra con otra.']);

    $this->assertGuest();
});

it('answers the live refresh of an operator of another business with 403', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('operator.print-jobs.list'))
        ->assertForbidden();
});

it('lets the superadmin work any business counter', function () {
    $this->actingAs(User::factory()->superadmin()->create())
        ->get(route('operator.print-jobs.index'))
        ->assertOk()
        ->assertSee('Configuración');
});

it('does not exist on the platform domain', function () {
    onPlatform();

    $this->actingAs(User::factory()->superadmin()->create())
        ->get(route('operator.print-jobs.index'))
        ->assertNotFound();
});

it('sends guests trying to print a waiting job to the login page', function () {
    $job = PrintJob::factory()->status(PrintJobStatus::Ready)->create(['location_id' => $this->location->id]);

    $this->post(route('operator.print-jobs.queue', $job))->assertRedirect(route('login'));

    expect($job->fresh()->status)->toBe(PrintJobStatus::Ready);
});

describe('index', function () {
    it('shows its active printers with their connection state and the latest jobs', function () {
        $this->printer->forceFill(['last_seen_at' => now()])->save();
        Printer::factory()->disabled()->create(['location_id' => $this->location->id, 'name' => 'Epson vieja']);
        Printer::factory()->create(['name' => 'Impresora ajena']);
        PrintJob::factory()->queuedOn($this->printer)->create(['original_name' => 'examen.pdf']);

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.index'))
            ->assertOk()
            ->assertSee($this->business->name)
            ->assertSee('Brother casa conectada')
            ->assertDontSee('Epson vieja')
            ->assertDontSee('Impresora ajena')
            ->assertSee('examen.pdf')
            ->assertSee('En cola');
    });

    it('never shows jobs of another business', function () {
        PrintJob::factory()->status(PrintJobStatus::Ready)->create(['original_name' => 'ajeno.pdf']);
        PrintJob::factory()->queuedOn(Printer::factory()->create())->create(['original_name' => 'otro-ajeno.pdf']);

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.index'))
            ->assertDontSee('ajeno.pdf');
    });
});

describe('list', function () {
    it('returns the waiting and recent jobs as HTML fragments', function () {
        PrintJob::factory()->queuedOn($this->printer)->create(['original_name' => 'examen.pdf']);
        PrintJob::factory()->status(PrintJobStatus::Ready)->create(['location_id' => $this->location->id, 'original_name' => 'tarea.pdf']);

        $response = $this->actingAs($this->operator)->getJson(route('operator.print-jobs.list'))->assertOk();

        expect($response->json('ready'))->toContain('tarea.pdf')->not->toContain('examen.pdf')
            ->and($response->json('recent'))->toContain('examen.pdf')->not->toContain('tarea.pdf');
    });

    it('shows when each waiting job came in, in the shop\'s time', function () {
        config(['printing.display_timezone' => 'America/Mexico_City']);
        $this->travelTo('2026-12-07 19:38:00');
        PrintJob::factory()->status(PrintJobStatus::Ready)->create(['location_id' => $this->location->id, 'created_at' => '2026-12-03 19:38:00']);

        $ready = $this->actingAs($this->operator)->getJson(route('operator.print-jobs.list'))->json('ready');

        expect($ready)->toContain('Creado el 3 de diciembre, 1:38 p. m. (hace 4 días)');
    });
});

describe('qr', function () {
    it('returns the QR code of the business customer page', function () {
        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.qr'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml');
    });
});

describe('store', function () {
    it('queues the uploaded PDF on the chosen printer', function () {
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [pdfUpload()],
                'printer_id' => $this->printer->id,
                'copies' => 2,
                'color' => '1',
                'duplex' => 'long',
                'page_range' => ' 1 - 3, 5 ',
            ])
            ->assertRedirect(route('operator.print-jobs.index'))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'Brother casa'));

        $job = PrintJob::sole();
        expect($job)
            ->status->toBe(PrintJobStatus::Queued)
            ->channel->toBe(Channel::Web)
            ->printer_id->toBe($this->printer->id)
            ->original_name->toBe('tarea.pdf')
            ->copies->toBe(2)
            ->color->toBeTrue()
            ->duplex->toBe(Duplex::Long)
            ->page_range->toBe('1-3,5');
        Storage::disk('local')->assertExists($job->pdf_path);
    });

    it('defaults to black and white, single sided, all pages', function () {
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [pdfUpload()],
                'printer_id' => $this->printer->id,
                'copies' => 1,
                'duplex' => 'simplex',
                'page_range' => '',
            ])
            ->assertRedirect(route('operator.print-jobs.index'));

        expect(PrintJob::sole())
            ->color->toBeFalse()
            ->duplex->toBe(Duplex::Simplex)
            ->page_range->toBeNull();
    });

    it('requires a file, a printer, copies and sides', function () {
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [])
            ->assertSessionHasErrors([
                'files' => 'Elige un archivo o tus fotos, o busca una imagen.',
                'printer_id',
                'copies',
                'duplex',
            ]);

        expect(PrintJob::count())->toBe(0);
    });

    it('rejects a file that is not a PDF even if it is named .pdf', function () {
        // A real file, not UploadedFile::fake(): fakes report their MIME type from the name.
        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, 'just some text');
        $renamedText = new UploadedFile($path, 'tarea.pdf', 'application/pdf', null, true);

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [$renamedText],
                'printer_id' => $this->printer->id,
                'copies' => 1,
                'duplex' => 'simplex',
            ])
            ->assertSessionHasErrors(['files' => 'Ese tipo de archivo no lo puedo imprimir. Recibo PDF, Word, Excel, PowerPoint, Publisher y fotos (JPG, PNG, HEIC o WEBP).']);
    });

    it('rejects a malformed page range', function (string $pageRange) {
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [pdfUpload()],
                'printer_id' => $this->printer->id,
                'copies' => 1,
                'duplex' => 'simplex',
                'page_range' => $pageRange,
            ])
            ->assertSessionHasErrors(['page_range' => 'Escribe las páginas así: 1-3, 5']);
    })->with(['letters' => 'uno', 'open range' => '3-', 'semicolon' => '1;2']);

    it('rejects color on a black and white printer', function () {
        $printer = Printer::factory()->create(['location_id' => $this->location->id, 'supports_color' => false]);

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [pdfUpload()],
                'printer_id' => $printer->id,
                'copies' => 1,
                'color' => '1',
                'duplex' => 'simplex',
            ])
            ->assertSessionHasErrors(['color' => 'Esta impresora solo imprime en blanco y negro.']);

        expect(PrintJob::count())->toBe(0);
    });

    it('rejects a printer of another business', function () {
        $printer = Printer::factory()->create();

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [pdfUpload()],
                'printer_id' => $printer->id,
                'copies' => 1,
                'duplex' => 'simplex',
            ])
            ->assertSessionHasErrors(['printer_id' => 'Elige una impresora activa.']);

        expect(PrintJob::count())->toBe(0);
    });

    it('rejects a disabled printer', function () {
        $printer = Printer::factory()->disabled()->create(['location_id' => $this->location->id]);

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.store'), [
                'files' => [pdfUpload()],
                'printer_id' => $printer->id,
                'copies' => 1,
                'duplex' => 'simplex',
            ])
            ->assertSessionHasErrors(['printer_id' => 'Elige una impresora activa.']);
    });
});

describe('queue', function () {
    beforeEach(function () {
        $this->customer = Customer::factory()->create(['business_id' => $this->business->id, 'phone' => '7441234521', 'profile_name' => 'Ana']);
        $this->job = PrintJob::factory()->status(PrintJobStatus::Ready)->create([
            'location_id' => $this->printer->location_id,
            'customer_id' => $this->customer->id,
            'folio' => '7-4521',
            'copies' => 1,
            'color' => false,
        ]);
    });

    it('returns 404 for a job of another business', function () {
        $foreign = PrintJob::factory()->status(PrintJobStatus::Ready)->create();

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.queue', $foreign), ['copies' => 1, 'duplex' => 'simplex'])
            ->assertNotFound();

        expect($foreign->fresh()->status)->toBe(PrintJobStatus::Ready);
    });

    it('shows an Imprimir button with the customer for jobs waiting in ready', function () {
        $ready = $this->actingAs($this->operator)->getJson(route('operator.print-jobs.list'))->json('ready');

        expect($ready)
            ->toContain('#7-4521')
            ->toContain('Ana')
            ->toContain('744 123 4521')
            ->toContain(route('operator.print-jobs.queue', $this->job));
    });

    it('applies the operator options and sends the job to the location printer', function () {
        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.queue', $this->job), [
                'copies' => 3,
                'color' => '1',
                'duplex' => 'short',
                'page_range' => '2',
            ])
            ->assertRedirect(route('operator.print-jobs.index'))
            ->assertSessionHas('status', 'Folio #7-4521 enviado a Brother casa.');

        expect($this->job->fresh())
            ->status->toBe(PrintJobStatus::Queued)
            ->printer_id->toBe($this->printer->id)
            ->copies->toBe(3)
            ->color->toBeTrue()
            ->duplex->toBe(Duplex::Short)
            ->page_range->toBe('2');
    });

    it('does not print a job that is no longer waiting', function () {
        $this->job->forceFill(['status' => PrintJobStatus::Queued])->save();

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.queue', $this->job), ['copies' => 5, 'duplex' => 'simplex'])
            ->assertRedirect(route('operator.print-jobs.index'))
            ->assertSessionHasErrorsIn('queue', ['job' => 'El folio #7-4521 ya no está esperando para imprimirse.']);

        expect($this->job->fresh()->copies)->toBe(1);
    });

    it('rejects color when the location printer is black and white', function () {
        $this->printer->update(['supports_color' => false]);

        $this->actingAs($this->operator)
            ->post(route('operator.print-jobs.queue', $this->job), ['copies' => 1, 'color' => '1', 'duplex' => 'simplex'])
            ->assertSessionHasErrorsIn('queue', ['color' => 'Esta impresora solo imprime en blanco y negro.']);

        expect($this->job->fresh()->status)->toBe(PrintJobStatus::Ready);
    });
});

function printedJob(Printer $printer, array $attributes = []): PrintJob
{
    $job = PrintJob::factory()->queuedOn($printer)->create([
        'channel' => Channel::Web, 'original_name' => 'curp.pdf', 'copies' => 2, 'color' => true,
        'status' => PrintJobStatus::Printed, 'printed_at' => now(), 'folio' => null, ...$attributes,
    ]);
    $job->assignFolio();
    if ($job->pdf_path !== null) {
        Storage::disk('local')->put($job->pdf_path, file_get_contents(base_path('tests/Fixtures/one-page.pdf')));
    }

    return $job;
}

it('shows Reimprimir and Descargar on a printed page or counter job', function () {
    $job = printedJob($this->printer);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.index'))
        ->assertOk()
        ->assertSee(route('operator.print-jobs.reprint', $job))
        ->assertSee(route('operator.print-jobs.download', $job));
});

it('reprints a printed job at no charge, with the same options and the reason', function () {
    $job = printedJob($this->printer);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.reprint', $job), ['reason' => 'jam'])
        ->assertRedirect(route('operator.print-jobs.index'))
        ->assertSessionHas('status', "Folio #{$job->folio} enviado otra vez a Brother casa, sin cobrar.");

    $reprint = PrintJob::where('reprint_of_id', $job->id)->sole();
    expect($reprint)
        ->status->toBe(PrintJobStatus::Queued)
        ->printer_id->toBe($this->printer->id)
        ->copies->toBe(2)
        ->color->toBeTrue()
        ->price->toBe('0.00')
        ->reprint_reason->toBe(ReprintReason::Jam)
        ->reprinted_by->toBe($this->operator->id)
        ->and($reprint->pdf_path)->not->toBe($job->pdf_path)
        ->and(Storage::disk('local')->exists($reprint->pdf_path))->toBeTrue()
        ->and($job->fresh()->status)->toBe(PrintJobStatus::Printed);

    // The reprint row says what it reprints and offers no reprint of its own.
    $this->get(route('operator.print-jobs.index'))
        ->assertSee("reimpresión de #{$job->folio}")
        ->assertDontSee(route('operator.print-jobs.reprint', $reprint));
});

it('reprints only some pages of a counter job, once', function () {
    $job = printedJob($this->printer, ['total_pages' => 5]);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.reprint', $job), ['reason' => 'smudged', 'what' => 'pages', 'pages' => [0 => '2, 4-5']])
        ->assertSessionHasNoErrors();

    expect(PrintJob::where('reprint_of_id', $job->id)->sole())
        ->page_range->toBe('2,4-5')
        ->copies->toBe(1);
});

it('reprints on the active printer when the original one was switched off', function () {
    $job = printedJob($this->printer);
    $this->printer->update(['status' => PrinterStatus::Disabled]);
    $epson = Printer::factory()->create(['location_id' => $this->location->id, 'name' => 'Epson L3250']);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.reprint', $job), ['reason' => 'smudged'])
        ->assertSessionHas('status', "Folio #{$job->folio} enviado otra vez a Epson L3250, sin cobrar.");

    expect(PrintJob::where('reprint_of_id', $job->id)->sole()->printer_id)->toBe($epson->id);
});

it('only reprints printed jobs that still have their file', function (array $state) {
    $job = printedJob($this->printer, $state);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.reprint', $job), ['reason' => 'jam'])
        ->assertSessionHasErrors(['job'], null, 'queue');

    expect(PrintJob::whereNotNull('reprint_of_id')->count())->toBe(0);
})->with([
    'still in the printer queue' => [['status' => PrintJobStatus::Queued]],
    'failed' => [['status' => PrintJobStatus::Failed]],
    'file deleted' => [['pdf_path' => null]],
]);

it('asks why a job is reprinted', function () {
    $job = printedJob($this->printer);

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.reprint', $job), ['reason' => 'porque sí'])
        ->assertSessionHasErrors(['reason' => 'Elige por qué se reimprime.'], null, 'queue');
});

it('downloads the job PDF with its original name', function () {
    $job = printedJob($this->printer);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.download', $job))
        ->assertOk()
        ->assertDownload('curp.pdf');
});

it('says when the job file was already deleted', function () {
    $job = printedJob($this->printer);
    Storage::disk('local')->delete($job->pdf_path);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.download', $job))
        ->assertRedirect(route('operator.print-jobs.index'))
        ->assertSessionHasErrors(['job' => "El archivo del folio #{$job->folio} ya se borró."], null, 'queue');
});

it('never reprints or downloads another business\'s job', function (string $method, string $route) {
    $other = Printer::factory()->create();
    $job = printedJob($other);

    $this->actingAs($this->operator)
        ->call($method, route($route, $job), ['reason' => 'jam'])
        ->assertNotFound();
})->with([
    'reprint' => ['POST', 'operator.print-jobs.reprint'],
    'download' => ['GET', 'operator.print-jobs.download'],
]);

it('closes the shop for the day from the counter, and opens it again', function () {
    $this->travelTo(Carbon::parse('2026-12-09 11:00', 'America/Mexico_City'));
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertSee('Abierto')->assertSee('Hoy cerramos a las 6 pm.')->assertSee('Cerrar hoy');

    $this->actingAs($this->operator)->post(route('operator.print-jobs.close-today'))
        ->assertRedirect(route('operator.print-jobs.index'))
        ->assertSessionHas('status', 'Listo, hoy queda cerrado. El bot avisa que abren mañana a las 9 am.');
    expect($this->business->fresh()->isOpen())->toBeFalse();
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))
        ->assertSee('Hoy está cerrado. El bot toma los pedidos y avisa que abren mañana a las 9 am.')
        ->assertSee('Volver a abrir');

    $this->travelTo(Carbon::parse('2026-12-10 09:30', 'America/Mexico_City'));
    expect($this->business->fresh()->isOpen())->toBeTrue(); // Next day it opens by itself.

    $this->business->closeToday();
    $this->actingAs($this->operator)->post(route('operator.print-jobs.reopen'))->assertSessionHas('status', 'Listo, ya está abierto otra vez.');
    expect($this->business->fresh()->isOpen())->toBeTrue();
});
