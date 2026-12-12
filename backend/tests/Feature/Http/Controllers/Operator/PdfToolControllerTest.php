<?php

use App\Enums\PrintJobStatus;
use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Documents\PdfEditor;
use App\Services\Documents\PdfTools;
use App\Services\Documents\PdfWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;

beforeEach(function () {
    $this->business = onBusiness(Business::factory()->create());
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id]);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
    Storage::fake(config('printing.disk'));
});

afterEach(fn () => File::deleteDirectory(storage_path('app/pdf-tools')));

/**
 * A PDF with numbered pages.
 */
function pagesPdf(int $pages, string $name = 'tarea.pdf'): UploadedFile
{
    $pdf = new FPDF('P', 'mm', 'Letter');
    $pdf->SetFont('Helvetica', 'B', 40);
    for ($page = 1; $page <= $pages; $page++) {
        $pdf->AddPage();
        $pdf->Text(40, 60, "Pagina {$page}");
    }

    return UploadedFile::fake()->createWithContent($name, $pdf->Output('S'));
}

function withoutQpdf(): bool
{
    return (new ExecutableFinder)->find(config('documents.qpdf')) === null;
}

it('shows the four tools to the operator, and only to them', function () {
    $this->get(route('operator.pdf-tools.index'))->assertRedirect(route('login'));

    $this->actingAs($this->operator)->get(route('operator.pdf-tools.index'))
        ->assertOk()
        ->assertSee('Unir varios PDF en uno')
        ->assertSee('Separar')
        ->assertSee('Girar')
        ->assertSee('Números de página');
    $this->actingAs($this->operator)->get(route('operator.pdf-tools.index', ['tool' => 'split']))->assertSee('Sacar o separar páginas');
});

it('joins PDFs in the order given', function () {
    $this->actingAs($this->operator)
        ->post(route('operator.pdf-tools.merge'), ['files' => [pagesPdf(2, 'Portada.pdf'), pagesPdf(3, 'Tema.pdf')]])
        ->assertRedirect();

    $dir = glob(storage_path("app/pdf-tools/{$this->business->id}/*"))[0];
    expect(app(PdfTools::class)->pageCount("{$dir}/file.pdf"))->toBe(5)
        ->and(file_get_contents("{$dir}/name.txt"))->toBe('Portada y 1 más.pdf');
})->skip(withoutQpdf(...), 'qpdf is not installed here');

it('asks for at least two PDFs to join, and only PDFs', function () {
    $this->actingAs($this->operator)->from(route('operator.pdf-tools.index'))
        ->post(route('operator.pdf-tools.merge'), ['files' => [pagesPdf(1)]])
        ->assertSessionHasErrors(['files' => 'Elige al menos 2 PDF para unirlos.']);

    $this->actingAs($this->operator)->from(route('operator.pdf-tools.index'))
        ->post(route('operator.pdf-tools.merge'), ['files' => [pagesPdf(1), UploadedFile::fake()->image('foto.jpg')]])
        ->assertSessionHasErrors(['files.1' => 'Todos los archivos deben ser PDF.']);
});

it('says when the PDFs to join are too big together', function () {
    config(['printing.max_request_mb' => 1]);

    $this->actingAs($this->operator)->get(route('operator.pdf-tools.index'))->assertSee('máximo 1 MB entre todos');
    $this->actingAs($this->operator)->from(route('operator.pdf-tools.index'))
        ->post(route('operator.pdf-tools.merge'), ['files' => [
            UploadedFile::fake()->create('a.pdf', 600, 'application/pdf'),
            UploadedFile::fake()->create('b.pdf', 600, 'application/pdf'),
        ]])
        ->assertSessionHasErrors(['files' => 'Juntos pesan más de 1 MB. Quita alguno y únelos en dos partes.']);
});

it('takes out some pages into one PDF', function () {
    $response = $this->actingAs($this->operator)
        ->post(route('operator.pdf-tools.split'), ['file' => pagesPdf(10), 'pages' => '1-3, 8', 'mode' => 'extract']);

    $dir = glob(storage_path("app/pdf-tools/{$this->business->id}/*"))[0];
    $response->assertRedirect(route('operator.pdf-tools.show', basename($dir)));
    expect(app(PdfTools::class)->pageCount("{$dir}/file.pdf"))->toBe(4)
        ->and(file_get_contents("{$dir}/name.txt"))->toBe('tarea (págs. 1-3, 8).pdf');
})->skip(withoutQpdf(...), 'qpdf is not installed here');

it('splits each group of pages into its own PDF, in a zip', function () {
    $response = $this->actingAs($this->operator)
        ->post(route('operator.pdf-tools.split'), ['file' => pagesPdf(10), 'pages' => '1-3, 8', 'mode' => 'separate']);

    $response->assertOk()->assertDownload('tarea separado.zip');
    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    expect([$zip->getNameIndex(0), $zip->getNameIndex(1)])->toBe(['tarea (págs. 1-3).pdf', 'tarea (págs. 8).pdf']);
    $zip->close();
})->skip(withoutQpdf(...), 'qpdf is not installed here');

it('says when the pages asked for are not in the file', function () {
    $this->actingAs($this->operator)->from(route('operator.pdf-tools.index', ['tool' => 'split']))
        ->post(route('operator.pdf-tools.split'), ['file' => pagesPdf(3), 'pages' => '7-9', 'mode' => 'extract'])
        ->assertSessionHasErrors(['pages' => 'El archivo solo tiene 3 páginas.']);

    $this->actingAs($this->operator)->from(route('operator.pdf-tools.index', ['tool' => 'split']))
        ->post(route('operator.pdf-tools.split'), ['file' => pagesPdf(3), 'pages' => 'todas', 'mode' => 'extract'])
        ->assertSessionHasErrors(['pages' => 'Escribe solo números, comas y guiones, por ejemplo: 1-3, 8.']);
});

it('shows each page to rotate, then rotates the chosen ones', function () {
    $response = $this->actingAs($this->operator)->post(route('operator.pdf-tools.rotate.upload'), ['file' => pagesPdf(3, 'Escaneo.pdf')]);
    $token = basename(glob(storage_path("app/pdf-tools/{$this->business->id}/*"))[0]);
    $response->assertRedirect(route('operator.pdf-tools.rotate.edit', $token));

    $this->actingAs($this->operator)->get(route('operator.pdf-tools.rotate.edit', $token))
        ->assertOk()
        ->assertSee('Escaneo.pdf')
        ->assertSee('name="angles[3]"', false);
    $this->actingAs($this->operator)->get(route('operator.pdf-tools.page', [$token, 2]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg');

    $rotated = $this->actingAs($this->operator)->post(route('operator.pdf-tools.rotate', $token), ['angles' => [1 => 0, 2 => 90, 3 => 180]]);
    $result = basename((string) $rotated->headers->get('Location'));
    $rotated->assertRedirect(route('operator.pdf-tools.show', $result));

    $info = Process::run([config('documents.pdfinfo'), '-f', '1', '-l', '3', storage_path("app/pdf-tools/{$this->business->id}/{$result}/file.pdf")])->output();
    preg_match_all('/^Page\s+(\d+) rot:\s+(\d+)/m', $info, $matches);
    expect(array_map(intval(...), $matches[2]))->toBe([0, 90, 180])
        ->and(file_get_contents(storage_path("app/pdf-tools/{$this->business->id}/{$result}/name.txt")))->toBe('Escaneo.pdf');
})->skip(withoutQpdf(...), 'qpdf is not installed here');

it('numbers the pages, leaving the cover without one', function () {
    $response = $this->actingAs($this->operator)->post(route('operator.pdf-tools.number'), [
        'file' => pagesPdf(3, 'Tesis.pdf'), 'position' => 'bottom-right', 'format' => 'total', 'first' => 5, 'skip_cover' => '1',
    ]);

    $dir = glob(storage_path("app/pdf-tools/{$this->business->id}/*"))[0];
    $response->assertRedirect(route('operator.pdf-tools.show', [basename($dir), 'page' => 2]));
    $text = fn (int $page): string => Process::run(['pdftotext', '-f', (string) $page, '-l', (string) $page, "{$dir}/file.pdf", '-'])->output();
    expect($text(1))->toContain('Pagina 1')->not->toContain('de 6')
        ->and($text(2))->toContain('Pagina 2')->toContain('Página 5 de 6')
        ->and($text(3))->toContain('Página 6 de 6')
        ->and(file_get_contents("{$dir}/name.txt"))->toBe('Tesis (numerado).pdf');

    $this->actingAs($this->operator)->get(route('operator.pdf-tools.show', [basename($dir), 'page' => 2]))->assertOk()->assertSee('alt="Página 2"', false);
})->skip(withoutQpdf(...), 'qpdf is not installed here');

it('puts the number upright at the foot of turned and wide pages', function () {
    $pdf = new FPDF('P', 'mm', 'Letter');
    $pdf->AddPage();
    $pdf->AddPage('L');
    $pdf->AddPage('P', 'Letter', 90);

    $this->actingAs($this->operator)->post(route('operator.pdf-tools.number'), [
        'file' => UploadedFile::fake()->createWithContent('mixto.pdf', $pdf->Output('S')), 'position' => 'bottom-center', 'format' => 'number', 'first' => 1,
    ])->assertRedirect();

    $path = glob(storage_path("app/pdf-tools/{$this->business->id}/*/file.pdf"))[0];
    $output = Process::run(['pdftotext', '-bbox', $path, '-'])->output();
    preg_match_all('/<page width="([\d.]+)" height="([\d.]+)">\s*<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(\d)</', $output, $pages, PREG_SET_ORDER);
    expect($pages)->toHaveCount(3);
    foreach ($pages as $i => [, $width, $height, $left, , $right, $bottom, $number]) {
        // pdftotext gives a turned page's size before turning it.
        [$width, $height] = $i === 2 ? [$height, $width] : [$width, $height];
        expect((int) $number)->toBe($i + 1)
            ->and(abs(((float) $left + (float) $right) / 2 - (float) $width / 2))->toBeLessThan(3.0)
            ->and((float) $height - (float) $bottom)->toBeBetween(20.0, 40.0);
    }
})->skip(withoutQpdf(...), 'qpdf is not installed here');

it('does not number a file that is only a cover', function () {
    $this->actingAs($this->operator)->from(route('operator.pdf-tools.index', ['tool' => 'number']))
        ->post(route('operator.pdf-tools.number'), ['file' => pagesPdf(1), 'position' => 'bottom-center', 'format' => 'number', 'first' => 1, 'skip_cover' => '1'])
        ->assertSessionHasErrors(['skip_cover']);
});

it('prints the result like any file from the counter', function () {
    $token = app(PdfWorkspace::class)->put($this->business, pagesPdf(2)->getContent(), 'Unido.pdf');

    $this->actingAs($this->operator)->get(route('operator.pdf-tools.show', $token))
        ->assertOk()
        ->assertSee('Unido.pdf')
        ->assertSee('2 páginas');

    $this->actingAs($this->operator)
        ->post(route('operator.print-jobs.store'), ['pdf_token' => $token, 'printer_id' => $this->printer->id, 'copies' => 2, 'duplex' => 'simplex', 'color' => 0])
        ->assertRedirect(route('operator.print-jobs.index'));

    expect(PrintJob::sole())
        ->status->toBe(PrintJobStatus::Queued)
        ->original_name->toBe('Unido.pdf')
        ->total_pages->toBe(2)
        ->copies->toBe(2);
});

it('keeps each shop\'s files to itself, and only for a while', function () {
    $other = Business::factory()->create();
    $workspace = app(PdfWorkspace::class);
    $token = $workspace->put($this->business, '%PDF-1.4 test', 'a.pdf');

    expect($workspace->path($this->business, $token))->not->toBeNull()
        ->and($workspace->path($other, $token))->toBeNull()
        ->and($workspace->path($this->business, '../../etc'))->toBeNull();

    $this->actingAs($this->operator)->get(route('operator.pdf-tools.download', $token))->assertOk()->assertDownload('a.pdf');

    $this->travel(PdfWorkspace::HOURS + 1)->hours();
    expect($workspace->path($this->business, $token))->toBeNull();
    $this->actingAs($this->operator)->get(route('operator.pdf-tools.show', $token))
        ->assertRedirect(route('operator.pdf-tools.index'));
});

it('writes page lists the short way', function (array $pages, string $range) {
    expect(PdfEditor::range($pages))->toBe($range);
})->with([
    [[1, 2, 3, 8], '1-3,8'],
    [[5], '5'],
    [[1, 3, 4, 5, 9, 10], '1,3-5,9-10'],
]);
