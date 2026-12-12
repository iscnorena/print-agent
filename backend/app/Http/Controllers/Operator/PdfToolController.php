<?php

namespace App\Http\Controllers\Operator;

use App\Enums\PrinterStatus;
use App\Exceptions\MediaRejected;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\PrintJob;
use App\Services\Documents\PageNumbering;
use App\Services\Documents\PdfEditor;
use App\Services\Documents\PdfTools;
use App\Services\Documents\PdfWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * The counter's PDF tools: join several PDFs, take or split out pages,
 * rotate pages and number them. The result is downloaded or printed like any other file.
 */
class PdfToolController extends Controller
{
    public const TOOLS = ['merge' => 'Unir', 'split' => 'Separar', 'rotate' => 'Girar', 'number' => 'Números de página'];

    /** More pages than this are not shown one by one to rotate. */
    public const MAX_ROTATE_PAGES = 120;

    public function __construct(private PdfWorkspace $workspace, private PdfEditor $editor, private PdfTools $tools) {}

    public function index(Request $request): View
    {
        $tool = $request->query('tool');

        return view('operator.pdf-tools.index', [
            'tool' => isset(self::TOOLS[$tool]) ? $tool : 'merge',
        ]);
    }

    public function merge(Request $request, Business $business): RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:2', 'max:20'],
            'files.*' => self::pdfRule(),
        ], self::messages() + ['files.min' => 'Elige al menos 2 PDF para unirlos.', 'files.required' => 'Elige al menos 2 PDF para unirlos.']);

        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('files'));
        $maxMb = config('printing.max_request_mb');
        if (array_sum(array_map(fn (UploadedFile $file): int => (int) $file->getSize(), $files)) > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages(['files' => "Juntos pesan más de {$maxMb} MB. Quita alguno y únelos en dos partes."]);
        }
        $pdf = $this->edit(fn (): string => $this->editor->merge(array_map(fn (UploadedFile $file): string => $file->getRealPath(), $files)));
        $first = PdfWorkspace::cleanName($files[0]->getClientOriginalName());
        $name = Str::beforeLast($first, '.pdf').' y '.(count($files) - 1).' más.pdf';

        return $this->result($business, $pdf, $name);
    }

    public function split(Request $request, Business $business): Response
    {
        $request->validate([
            'file' => self::pdfRule(),
            'pages' => ['required', 'string', 'max:200', 'regex:/^[\d\s,\-]+$/'],
            'mode' => ['required', Rule::in(['extract', 'separate'])],
        ], self::messages() + [
            'pages.required' => 'Escribe las páginas, por ejemplo: 1-3, 8.',
            'pages.regex' => 'Escribe solo números, comas y guiones, por ejemplo: 1-3, 8.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $total = $this->edit(fn (): int => $this->tools->pageCount($file->getRealPath()));
        $name = Str::beforeLast(PdfWorkspace::cleanName($file->getClientOriginalName()), '.pdf');
        $parts = array_values(array_filter(array_map(
            fn (string $part): array => PrintJob::pagesInRange(preg_replace('/\s+/', '', $part), $total),
            explode(',', (string) $request->input('pages')),
        )));
        if ($parts === []) {
            throw ValidationException::withMessages(['pages' => $total === 1 ? 'El archivo solo tiene 1 página.' : "El archivo solo tiene {$total} páginas."]);
        }

        if ($request->input('mode') === 'extract') {
            $pages = array_values(array_unique(array_merge(...$parts)));
            $pdf = $this->edit(fn (): string => $this->editor->extract($file->getRealPath(), $pages));

            return $this->result($business, $pdf, "{$name} (págs. ".str_replace(',', ', ', PdfEditor::range($pages)).').pdf');
        }

        // Each range in its own PDF, all together in a zip.
        File::ensureDirectoryExists(storage_path('app/tmp'));
        $zipPath = storage_path('app/tmp/separar-'.Str::uuid().'.zip');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        foreach ($parts as $pages) {
            $zip->addFromString("{$name} (págs. ".PdfEditor::range($pages).').pdf', $this->edit(fn (): string => $this->editor->extract($file->getRealPath(), $pages)));
        }
        $zip->close();

        return response()->download($zipPath, "{$name} separado.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * First step of "Girar": keep the PDF and show its pages.
     */
    public function rotateUpload(Request $request, Business $business): RedirectResponse
    {
        $request->validate(['file' => self::pdfRule()], self::messages());

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $pages = $this->edit(fn (): int => $this->tools->pageCount($file->getRealPath()));
        if ($pages > self::MAX_ROTATE_PAGES) {
            throw ValidationException::withMessages(['file' => 'Para girar, el PDF puede tener hasta '.self::MAX_ROTATE_PAGES." páginas; este tiene {$pages}. Sepáralo primero."]);
        }

        $token = $this->workspace->put($business, (string) file_get_contents($file->getRealPath()), $file->getClientOriginalName());

        return redirect()->route('operator.pdf-tools.rotate.edit', $token);
    }

    public function rotateEdit(Business $business, string $token): View|RedirectResponse
    {
        $path = $this->workspace->path($business, $token) ?? $this->gone();

        return view('operator.pdf-tools.rotate', [
            'token' => $token,
            'name' => $this->workspace->name($business, $token),
            'pages' => $this->tools->pageCount($path),
        ]);
    }

    public function rotate(Request $request, Business $business, string $token): RedirectResponse
    {
        $path = $this->workspace->path($business, $token) ?? $this->gone();
        $request->validate([
            'angles' => ['nullable', 'array'],
            'angles.*' => ['integer', Rule::in([0, ...PdfEditor::ANGLES])],
        ]);

        $angles = array_filter(array_map(intval(...), (array) $request->input('angles', [])));
        if ($angles === []) {
            return redirect()->route('operator.pdf-tools.rotate.edit', $token)->withErrors(['angles' => 'Gira al menos una página.']);
        }

        $pdf = $this->edit(fn (): string => $this->editor->rotate($path, $angles));

        return $this->result($business, $pdf, $this->workspace->name($business, $token));
    }

    public function number(Request $request, Business $business): RedirectResponse
    {
        $request->validate([
            'file' => self::pdfRule(),
            'position' => ['required', Rule::in(array_keys(PageNumbering::POSITIONS))],
            'format' => ['required', Rule::in(array_keys(PageNumbering::FORMATS))],
            'first' => ['required', 'integer', 'min:1', 'max:9999'],
        ], self::messages() + ['first.*' => 'Escribe desde qué número empezar, por ejemplo: 1.']);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $path = $file->getRealPath();
        $pages = $this->edit(fn (): int => $this->tools->pageCount($path));
        $skipCover = $request->boolean('skip_cover');
        if ($skipCover && $pages === 1) {
            throw ValidationException::withMessages(['skip_cover' => 'El archivo solo tiene 1 página: si es la portada, no queda nada que numerar.']);
        }

        $numbering = new PageNumbering($request->string('position')->toString(), $request->string('format')->toString(), $request->integer('first'), $skipCover);
        $pdf = $this->edit(function () use ($path, $pages, $numbering): string {
            $sizes = $this->tools->turnedPageSizes($path, $pages);

            return count($sizes) === $pages ? $this->editor->stamp($path, $numbering->overlay($sizes)) : throw MediaRejected::damaged();
        });
        $name = Str::beforeLast(PdfWorkspace::cleanName($file->getClientOriginalName()), '.pdf').' (numerado).pdf';

        // Show a page that has a number.
        return $this->result($business, $pdf, $name, $skipCover ? 2 : 1);
    }

    /**
     * A page of a kept PDF, small for choosing what to rotate, or large enough to read.
     */
    public function page(Request $request, Business $business, string $token, int $page): Response
    {
        $path = $this->workspace->path($business, $token);
        abort_if($path === null || $page < 1 || $page > self::MAX_ROTATE_PAGES, 404);

        try {
            $jpeg = $this->tools->renderPage($path, $page, $request->boolean('large') ? 110 : 36);
        } catch (\RuntimeException) {
            abort(404);
        }

        return response($jpeg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function show(Request $request, Business $business, string $token): View|RedirectResponse
    {
        $path = $this->workspace->path($business, $token) ?? $this->gone();

        $pages = $this->tools->pageCount($path);

        return view('operator.pdf-tools.result', [
            'token' => $token,
            'name' => $this->workspace->name($business, $token),
            'pages' => $pages,
            'shown' => max(1, min($pages, $request->integer('page', 1))),
            'printers' => $business->printers()->where('printers.status', PrinterStatus::Active)->orderBy('printers.name')->get(),
        ]);
    }

    public function download(Business $business, string $token): BinaryFileResponse
    {
        $path = $this->workspace->path($business, $token);
        abort_if($path === null, 404);

        return response()->download($path, $this->workspace->name($business, $token), ['Content-Type' => 'application/pdf']);
    }

    private function result(Business $business, string $pdf, string $name, int $shown = 1): RedirectResponse
    {
        return redirect()->route('operator.pdf-tools.show', [$this->workspace->put($business, $pdf, $name), ...($shown > 1 ? ['page' => $shown] : [])]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function edit(callable $work): mixed
    {
        try {
            return $work();
        } catch (MediaRejected $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
    }

    private function gone(): never
    {
        throw ValidationException::withMessages(['file' => 'Ese PDF ya se borró (se guardan '.PdfWorkspace::HOURS.' horas). Súbelo otra vez.'])
            ->redirectTo(route('operator.pdf-tools.index'));
    }

    /**
     * @return list<string>
     */
    private static function pdfRule(): array
    {
        return ['required', 'file', 'mimes:pdf', 'max:'.config('printing.max_upload_kb')];
    }

    /**
     * @return array<string, string>
     */
    private static function messages(): array
    {
        $tooBig = 'El archivo pesa demasiado (máximo '.intdiv(config('printing.max_upload_kb'), 1024).' MB).';

        return [
            'file.required' => 'Elige un PDF.',
            'file.mimes' => 'Ese archivo no es PDF.',
            'file.max' => $tooBig,
            'files.max' => 'Une máximo 20 PDF a la vez.',
            'files.*.mimes' => 'Todos los archivos deben ser PDF.',
            'files.*.max' => $tooBig,
        ];
    }
}
