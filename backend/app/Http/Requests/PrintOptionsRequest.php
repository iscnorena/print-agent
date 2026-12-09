<?php

namespace App\Http\Requests;

use App\Enums\Duplex;
use App\Exceptions\MediaRejected;
use App\Models\PrintJob;
use App\Services\Bot\OrderConversation;
use App\Services\Documents\ImageSheetComposer;
use App\Services\Documents\PreparedUpload;
use App\Services\Documents\UploadPreparer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Copies, color, sides and page range, validated the same way wherever they are
 * chosen: operator upload, customer upload and the operator's "Imprimir" button.
 */
abstract class PrintOptionsRequest extends FormRequest
{
    /** Photos in one upload (PHP takes 20 files per request by default). */
    public const MAX_FILES = 20;

    /**
     * Whether the printer that will take the job can print in color.
     */
    abstract protected function supportsColor(): bool;

    /**
     * Whether the printer that will take the job prints both sides by itself.
     */
    abstract protected function supportsDuplex(): bool;

    protected function colorUnavailableMessage(): string
    {
        return 'Esta impresora solo imprime en blanco y negro.';
    }

    protected function duplexUnavailableMessage(): string
    {
        return 'Esta impresora solo imprime a una cara.';
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'copies' => ['required', 'integer', 'min:1', 'max:100'],
            'color' => ['boolean'],
            'duplex' => ['required', Rule::enum(Duplex::class)],
            'page_range' => ['nullable', 'string', 'max:100', 'regex:/^\s*\d+(\s*-\s*\d+)?(\s*,\s*\d+(\s*-\s*\d+)?)*\s*$/'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->boolean('color') && ! $this->supportsColor()) {
                    $validator->errors()->add('color', $this->colorUnavailableMessage());
                }

                if ($this->enum('duplex', Duplex::class) !== Duplex::Simplex && ! $this->supportsDuplex()) {
                    $validator->errors()->add('duplex', $this->duplexUnavailableMessage());
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'copies.required' => 'Indica cuántas copias.',
            'copies.min' => 'Pide al menos una copia.',
            'copies.max' => 'Máximo 100 copias por trabajo.',
            'page_range.regex' => 'Escribe las páginas así: 1-3, 5',
        ];
    }

    /**
     * Print options in the shape PrintJobService expects.
     *
     * @return array{copies: int, color: bool, duplex: Duplex, page_range: ?string}
     */
    public function printOptions(): array
    {
        $pageRange = preg_replace('/\s+/', '', (string) $this->input('page_range'));

        return [
            'copies' => $this->integer('copies'),
            'color' => $this->boolean('color'),
            'duplex' => $this->enum('duplex', Duplex::class),
            'page_range' => $pageRange === '' ? null : $pageRange,
        ];
    }

    /**
     * Rules for the uploaded files, shared by the operator and customer pages: one
     * document or several photos. What each file really is gets checked by UploadPreparer.
     *
     * @return array<string, array<int, string>>
     */
    protected function fileRules(): array
    {
        return [
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['required', 'file', 'max:'.config('printing.max_upload_kb')],
            'images_per_sheet' => ['nullable', 'integer', 'min:1', 'max:'.OrderConversation::MAX_IMAGES_PER_SHEET],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function fileMessages(): array
    {
        $tooBig = 'El archivo pesa demasiado (máximo '.intdiv(config('printing.max_upload_kb'), 1024).' MB).';

        return [
            'files.required' => 'Elige un archivo o tus fotos.',
            'files.max' => 'Sube máximo '.self::MAX_FILES.' fotos a la vez.',
            'files.*.max' => $tooBig,
            'files.*.uploaded' => 'No se pudo subir el archivo; puede que pese demasiado.',
            ...array_fill_keys(
                ['images_per_sheet.integer', 'images_per_sheet.min', 'images_per_sheet.max'],
                'Elige de 1 a '.OrderConversation::MAX_IMAGES_PER_SHEET.' fotos por hoja.',
            ),
        ];
    }

    /**
     * The uploaded files, converted and ready to print; problems with them come
     * back as errors of the form.
     *
     * @throws ValidationException
     */
    public function preparedUpload(UploadPreparer $preparer): PreparedUpload
    {
        try {
            $upload = $preparer->prepare($this->uploads(), $this->integer('images_per_sheet') ?: 1, max(1, $this->integer('copies')));
        } catch (MediaRejected $e) {
            throw ValidationException::withMessages(['files' => $e->getMessage()]);
        }

        $this->checkPageRange($upload->photos > 0 ? null : $this->printOptions()['page_range'], $upload->pages());

        return $upload;
    }

    /**
     * The files to print: what was uploaded.
     *
     * @return non-empty-list<UploadedFile>
     */
    protected function uploads(): array
    {
        return array_values($this->file('files'));
    }

    /**
     * Print options for a prepared upload: photo sheets always print whole, and
     * with several per sheet the copies are already on them.
     *
     * @return array{copies: int, color: bool, duplex: Duplex, page_range: ?string}
     */
    public function printOptionsFor(PreparedUpload $upload): array
    {
        if ($upload->photos === 0) {
            return $this->printOptions();
        }

        $options = [...$this->printOptions(), 'page_range' => null];

        return ImageSheetComposer::copiesOnSheets($this->integer('images_per_sheet') ?: 1) ? [...$options, 'copies' => 1] : $options;
    }

    /**
     * @throws ValidationException when the range has none of the file's pages
     */
    public function checkPageRange(?string $range, ?int $totalPages): void
    {
        if ($range === null || $totalPages === null || PrintJob::pagesInRange($range, $totalPages) !== []) {
            return;
        }

        throw ValidationException::withMessages([
            'page_range' => $totalPages === 1 ? 'El archivo solo tiene 1 página.' : "El archivo solo tiene {$totalPages} páginas.",
        ])->errorBag($this->errorBag);
    }
}
