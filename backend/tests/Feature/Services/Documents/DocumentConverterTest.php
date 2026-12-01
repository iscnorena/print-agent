<?php

use App\Enums\OrderFileKind;
use App\Exceptions\MediaRejected;
use App\Services\Documents\DocumentConverter;
use App\Services\Documents\PdfTools;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

it('knows office files by MIME type or, for generic types, by name', function (string $mime, ?string $name, ?OrderFileKind $kind, ?string $extension) {
    expect(OrderFileKind::fromMime($mime, $name))->toBe($kind)
        ->and(OrderFileKind::documentExtension($mime, $name))->toBe($extension);
})->with([
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'a.docx', OrderFileKind::Document, 'docx'],
    'docx without name' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, OrderFileKind::Document, 'docx'],
    'pub as octet-stream' => ['application/octet-stream', 'Volante.PUB', OrderFileKind::Document, 'pub'],
    'pptx as zip' => ['application/zip', 'clase.pptx', OrderFileKind::Document, 'pptx'],
    'xls' => ['application/vnd.ms-excel', 'lista.xls', OrderFileKind::Document, 'xls'],
    'rtf' => ['text/rtf', null, OrderFileKind::Document, 'rtf'],
    'pdf' => ['application/pdf', 'a.pdf', OrderFileKind::Pdf, null],
    'photo' => ['image/jpeg', null, OrderFileKind::Image, null],
    'zip of photos' => ['application/zip', 'fotos.zip', null, null],
    'exe named docx' => ['application/x-msdownload', 'tarea.docx', null, null],
    'audio' => ['audio/ogg', null, null, null],
]);

it('checks that the bytes look like the office file they claim to be', function () {
    expect(DocumentConverter::looksLike('docx', "PK\x03\x04..."))->toBeTrue()
        ->and(DocumentConverter::looksLike('pub', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1..."))->toBeTrue()
        ->and(DocumentConverter::looksLike('rtf', '{\rtf1 hola}'))->toBeTrue()
        ->and(DocumentConverter::looksLike('docx', 'MZ executable'))->toBeFalse()
        ->and(DocumentConverter::looksLike('doc', "PK\x03\x04"))->toBeFalse();
});

it('runs LibreOffice without a screen and in its own profile', function () {
    Process::fake(fn () => Process::result(exitCode: 1, errorOutput: 'source file could not be loaded'));

    expect(fn () => (new DocumentConverter)->toPdf("PK\x03\x04", 'xlsx'))
        ->toThrow(MediaRejected::class, 'No pude abrir ese archivo de Excel. ¿Me lo mandas en PDF? (En Excel: Archivo → Guardar como → PDF.)');

    Process::assertRan(fn ($process) => in_array('--headless', $process->command, true)
        && in_array('--convert-to', $process->command, true)
        && collect($process->command)->contains(fn ($arg) => str_starts_with($arg, '-env:UserInstallation=file://'))
        && str_ends_with(end($process->command), 'documento.xlsx'));
    expect(glob(storage_path('app/tmp/convert-*')))->toBe([]);
});

it('converts a real Word file to PDF', function () {
    $dir = storage_path('app/tmp/fixture-'.uniqid());
    mkdir($dir, 0777, true);
    file_put_contents("{$dir}/tarea.txt", "Tarea de inglés\nPágina de prueba");
    Process::run([config('documents.soffice'), '-env:UserInstallation=file://'.$dir.'/perfil', '--headless', '--convert-to', 'docx', '--outdir', $dir, "{$dir}/tarea.txt"]);
    $docx = (string) @file_get_contents("{$dir}/tarea.docx");
    Process::run(['rm', '-rf', $dir]);

    $pdf = (new DocumentConverter)->toPdf($docx, 'docx');
    $path = tempnam(sys_get_temp_dir(), 'converted-');
    file_put_contents($path, $pdf);

    expect($pdf)->toStartWith('%PDF-')
        ->and(app(PdfTools::class)->pageCount($path))->toBe(1);
    unlink($path);
})->skip(fn () => (new ExecutableFinder)->find(config('documents.soffice')) === null, 'LibreOffice is not installed here');
