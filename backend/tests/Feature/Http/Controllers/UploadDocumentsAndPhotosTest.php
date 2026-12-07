<?php

use App\Enums\PrintJobStatus;
use App\Enums\PrintMode;
use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Documents\PdfTools;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

const DOCX = "PK\x03\x04 word";

beforeEach(function () {
    Storage::fake('local');
    $this->business = onBusiness(Business::factory()->create(['price_bw' => 1, 'price_color_half' => 5, 'price_color_full' => 7]));
    $this->location = Location::factory()->printMode(PrintMode::Manual)->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id, 'supports_color' => true, 'name' => 'Epson']);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
    $this->send = fn (array $files, array $options = []) => $this->post(route('customer.uploads.store'), [
        'files' => $files, 'phone' => '7441234521', 'copies' => 1, 'duplex' => 'simplex', ...$options,
    ]);
    $this->printNow = fn (array $files, array $options = []) => $this->actingAs($this->operator)->post(route('operator.print-jobs.store'), [
        'files' => $files, 'printer_id' => $this->printer->id, 'copies' => 1, 'duplex' => 'simplex', ...$options,
    ]);
});

it('converts a customer\'s Word file, keeps the original and prices it', function () {
    fakeConverter(pdfWithColor([1, 0.3, 0]));

    ($this->send)([uploadOf(DOCX, 'Tarea.docx')], ['color' => '1', 'copies' => 2])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('submitted', fn (array $submitted) => $submitted['total'] === '$26' && $submitted['converted'] && $submitted['pages'] === 3);

    $job = PrintJob::sole();
    expect($job)
        ->status->toBe(PrintJobStatus::Ready)
        ->original_name->toBe('Tarea.docx')
        ->total_pages->toBe(3)
        ->price->toBe('26.00')
        ->and($job->original_path)->toEndWith('.docx')
        ->and(Storage::disk('local')->get($job->original_path))->toBe(DOCX)
        ->and(Storage::disk('local')->get($job->pdf_path))->toStartWith('%PDF-');

    // The counter sees the total and can open the PDF or the original.
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertOk()->assertSee('$26')->assertSee('original=1');
    $this->get(route('operator.print-jobs.download', $job))->assertDownload('Tarea.pdf');
    $this->get(route('operator.print-jobs.download', [$job, 'original' => 1]))->assertDownload('Tarea.docx');
});

it('puts several photos on sheets as one job', function () {
    ($this->send)(
        [uploadOf(photoJpeg(200, 10, 10, 1600, 1200), 'a.jpg'), uploadOf(photoJpeg(10, 10, 200, 1600, 1200), 'b.jpg'), uploadOf(photoJpeg(10, 200, 10, 1600, 1200), 'c.jpg')],
        ['images_per_sheet' => 2, 'color' => '1', 'page_range' => '9'],
    )->assertSessionHasNoErrors()->assertSessionHas('submitted', fn (array $submitted) => $submitted['blurry'] === 0);

    $job = PrintJob::sole();
    expect($job)
        ->original_name->toBe('3 fotos, 2 por hoja')
        ->total_pages->toBe(2)
        ->page_range->toBeNull()
        ->original_path->toBeNull()
        ->and(app(PdfTools::class)->pageCount(Storage::disk('local')->path($job->pdf_path)))->toBe(2)
        // First sheet full of color, second one photo on half of it: different photos keep the space.
        ->and((float) $job->price)->toBe(12.0);
});

it('puts the copies of a photo on the sheets: 10 invitations at 4 per sheet are 3 sheets', function () {
    ($this->send)(
        [uploadOf(photoJpeg(200, 10, 10, 1600, 1200), 'invitacion.jpg')],
        ['images_per_sheet' => 4, 'copies' => 10, 'color' => '1'],
    )->assertSessionHasNoErrors();

    $job = PrintJob::sole();
    expect($job)
        ->original_name->toBe('invitacion.jpg × 10, 4 por hoja')
        ->total_pages->toBe(3)
        ->copies->toBe(1)
        ->and(app(PdfTools::class)->pageCount(Storage::disk('local')->path($job->pdf_path)))->toBe(3)
        ->and((float) $job->price)->toBe(21.0);
});

it('takes iPhone photos and warns when one would print blurry', function () {
    $dir = fakeHeifConvert(photoJpeg(120, 120, 120, 640, 480));

    ($this->send)([uploadOf("\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic", 'IMG_1.HEIC')])
        ->assertSessionHas('submitted', fn (array $submitted) => $submitted['blurry'] === 1);

    $this->get(route('customer.uploads.create'))->assertOk()->assertSee('puede salir borrosa');
    expect(PrintJob::sole()->original_name)->toBe('IMG_1.HEIC');
    File::deleteDirectory($dir);
});

it('prints documents and photos right away at the counter', function () {
    fakeConverter(pdfWithColor([0, 0]));

    ($this->printNow)([uploadOf("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 pub", 'volante.pub')])
        ->assertSessionHas('status', fn (string $status) => str_ends_with($status, 'enviado a Epson. Total: $2.'));
    ($this->printNow)([uploadOf(photoJpeg(9, 9, 9, 100, 100), 'x.jpg')], ['images_per_sheet' => 1])
        ->assertSessionHas('status', fn (string $status) => str_contains($status, '1 foto tiene poca resolución'));

    expect(PrintJob::where('status', PrintJobStatus::Queued)->count())->toBe(2);
});

it('prices a job again when the operator changes its options', function () {
    ($this->send)([uploadOf(pdfWithColor([1, 1, 0]), 'tarea.pdf')], ['color' => '1']);
    $job = PrintJob::sole();
    expect($job->price)->toBe('15.00');

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.queue', $job), ['copies' => 3, 'color' => '0', 'duplex' => 'simplex', 'page_range' => '2-3'])
        ->assertSessionHas('status', fn (string $status) => str_ends_with($status, 'Total: $6.'));

    expect($job->fresh()->price)->toBe('6.00');
});

it('rejects what it cannot print, without creating a job', function (Closure $files, string $message) {
    ($this->send)($files())->assertSessionHasErrors(['files' => $message]);
    ($this->printNow)($files())->assertSessionHasErrors(['files' => $message]);

    expect(PrintJob::count())->toBe(0);
})->with([
    'a photo and a document together' => [fn () => [uploadOf(photoJpeg(1, 1, 1), 'a.jpg'), uploadOf('%PDF-1.7', 'b.pdf')], 'Sube un documento a la vez, o varias fotos juntas.'],
    'a program named .docx' => [fn () => [uploadOf('MZ executable', 'a.docx')], 'No pude abrir ese archivo; parece dañado. ¿Me lo vuelves a mandar?'],
    'a damaged PDF' => [fn () => [uploadOf('%PDF-1.7 broken', 'a.pdf')], 'No pude abrir ese archivo; parece dañado. ¿Me lo vuelves a mandar?'],
]);

it('rejects more than 20 photos and pages the file does not have', function () {
    ($this->send)(array_map(fn (int $i) => uploadOf(photoJpeg(1, 1, 1, 10, 10), "{$i}.jpg"), range(1, 21)))
        ->assertSessionHasErrors(['files' => 'Sube máximo 20 fotos a la vez.']);
    ($this->send)([uploadOf(pdfWithColor([0, 0]), 'a.pdf')], ['page_range' => '5-8'])
        ->assertSessionHasErrors(['page_range' => 'El archivo solo tiene 2 páginas.']);

    expect(PrintJob::count())->toBe(0);
});

it('converts one document at a time', function () {
    fakeConverter(pdfWithColor([0]));
    Cache::lock('web-document-conversion', 60)->get();
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);

    ($this->send)([uploadOf(DOCX, 'a.docx')])->assertSessionHasErrors(['files' => 'Estamos convirtiendo otro archivo. Intenta otra vez en un minuto.']);
});

it('selects the pages of a range', function (?string $range, array $pages) {
    expect(PrintJob::pagesInRange($range, 5))->toBe($pages);
})->with([[null, [1, 2, 3, 4, 5]], ['1-3,5', [1, 2, 3, 5]], ['4-9', [4, 5]], ['3-1', [1, 2, 3]], ['2,2', [2]], ['8', []], ['1-999999999', [1, 2, 3, 4, 5]]]);
