<?php

use App\Enums\OrderFileKind;
use App\Enums\PaperSize;
use App\Enums\PrintMode;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Bot\OrderConversation;
use App\Services\Documents\FilePreparer;
use App\Services\Documents\PdfTools;
use App\Services\Orders\OrderCounter;
use App\Services\Orders\OrderQuote;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

const LETTER = [215.9, 279.4];
const A4 = [210, 297];
const OFICIO = [215.9, 340];

/**
 * @return list<array{float, float}>
 */
function sizesOf(string $pdf): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'sizes');
    file_put_contents($path, $pdf);
    $tools = app(PdfTools::class);

    return tap($tools->pageSizes($path, $tools->pageCount($path)), fn () => unlink($path));
}

it('fits every page whole to letter, each in its own orientation', function () {
    $file = app(FilePreparer::class)->prepare(pdfOfSizes([LETTER, A4, [297, 210], OFICIO, [80, 200], [700, 1000]]), 'application/pdf', 'mezcla.pdf');

    expect(sizesOf($file->pdf))->toBe([[612.0, 792.0], [612.0, 792.0], [792.0, 612.0], [612.0, 792.0], [612.0, 792.0], [612.0, 792.0]])
        ->and($file->pages)->toBe(6)
        ->and($file->resizedFrom)->toBe(PaperSize::Oficio)
        ->and($file->isConverted())->toBeTrue()
        // The red corner box is still on every page: nothing was cut.
        ->and(min($file->areas))->toBeGreaterThan(0);
});

it('leaves letter documents exactly as they came', function (array $sizes) {
    $pdf = pdfOfSizes($sizes);
    $file = app(FilePreparer::class)->prepare($pdf, 'application/pdf', 'carta.pdf');

    expect($file->pdf)->toBe($pdf)->and($file->resizedFrom)->toBeNull()->and($file->isConverted())->toBeFalse();
})->with(['portrait' => [[LETTER, LETTER]], 'landscape' => [[[279.4, 215.9]]], 'a millimeter off' => [[[215, 280]]]]);

it('names the size the customer sent', function (array $sizes, PaperSize $size) {
    expect(app(FilePreparer::class)->prepare(pdfOfSizes($sizes), 'application/pdf', 'x.pdf')->resizedFrom)->toBe($size);
})->with([
    'A4' => [[A4], PaperSize::A4],
    'Mexican oficio' => [[OFICIO], PaperSize::Oficio],
    'US legal' => [[[215.9, 355.6]], PaperSize::Oficio],
    'landscape oficio' => [[[340, 215.9]], PaperSize::Oficio],
    'phone scan' => [[A4, [700, 1000]], PaperSize::Other],
]);

it('prints the file as it came when it cannot be fitted', function (string $tool) {
    config(['documents.pdftocairo' => $tool]);
    $pdf = pdfOfSizes([A4]);

    $file = app(FilePreparer::class)->prepare($pdf, 'application/pdf', 'a4.pdf');

    expect($file->pdf)->toBe($pdf)->and($file->resizedFrom)->toBeNull();
})->with(['it fails' => 'false', 'it is not installed' => '/nonexistent/pdftocairo']);

it('still rejects a PDF with a password', function () {
    Process::fake(['*pdfinfo*' => Process::result(errorOutput: 'Command Line Error: Incorrect password', exitCode: 1)]);

    app(FilePreparer::class)->prepare('%PDF-1.7', 'application/pdf', 'x.pdf');
})->throws(MediaRejected::class, 'tiene contraseña');

it('tells the customer and the counter about an oficio file, and keeps the original', function () {
    Storage::fake('local');
    $business = onBusiness(Business::factory()->create());
    $location = Location::factory()->printMode(PrintMode::Manual)->create(['business_id' => $business->id]);
    Printer::factory()->create(['location_id' => $location->id]);
    $pdf = pdfOfSizes([OFICIO]);

    $this->followingRedirects()
        ->post(route('customer.uploads.store'), ['files' => [uploadOf($pdf, 'contrato.pdf')], 'phone' => '7441234521', 'copies' => 1, 'duplex' => 'simplex'])
        ->assertSee('Tu archivo es tamaño oficio')
        ->assertDontSee('Convertimos tu archivo a PDF');

    $job = PrintJob::sole();
    expect($job->resized_from)->toBe(PaperSize::Oficio)
        ->and(Storage::disk('local')->get($job->original_path))->toBe($pdf)
        ->and(sizesOf(Storage::disk('local')->get($job->pdf_path)))->toBe([[612.0, 792.0]]);

    $this->actingAs(User::factory()->create(['business_id' => $business->id]))
        ->get(route('operator.print-jobs.index'))->assertSee('oficio reducido a carta')->assertSee('original=1');
});

it('says it in the WhatsApp quote and gives the counter both files', function () {
    Storage::fake('local');
    $business = Business::factory()->create();
    $order = Order::factory()->create([
        'business_id' => $business->id, 'location_id' => Location::factory()->create(['business_id' => $business->id])->id,
        'customer_id' => Customer::factory()->create(['business_id' => $business->id])->id, 'color' => false, 'copies' => 1,
    ]);
    $dir = $order->storageDir();
    Storage::disk('local')->put("{$dir}/a.pdf", 'original');
    Storage::disk('local')->put("{$dir}/a-carta.pdf", 'letter');
    $order->files()->create([
        'kind' => OrderFileKind::Pdf, 'original_name' => 'contrato.pdf', 'mime' => 'application/pdf', 'size_bytes' => 8,
        'path' => "{$dir}/a.pdf", 'pdf_path' => "{$dir}/a-carta.pdf", 'pages' => 1, 'page_color_areas' => [0], 'resized_from' => PaperSize::Oficio,
    ]);
    $order->load('files');

    expect(OrderConversation::quoteText($order, new OrderQuote([], 1, 1)))->toContain('Tu archivo es tamaño oficio')
        ->and($order->optionsSummary())->toContain('oficio reducido a carta')
        ->and($order->files->first()->printablePath())->toBe("{$dir}/a-carta.pdf");

    $download = app(OrderCounter::class)->download($order);
    $zip = new ZipArchive;
    $zip->open($download['path']);
    expect([$zip->getFromName('1-contrato.pdf'), $zip->getFromName('1-contrato-carta.pdf')])->toBe(['original', 'letter']);
    $zip->close();
    unlink($download['path']);
});
