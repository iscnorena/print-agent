<?php

namespace App\Http\Requests\Operator;

use App\Enums\PrinterStatus;
use App\Http\Requests\PrintOptionsRequest;
use App\Models\Business;
use App\Models\Printer;
use App\Services\Documents\PreparedUpload;
use App\Services\Documents\UploadPreparer;
use App\Services\Images\PixabayClient;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StorePrintJobRequest extends PrintOptionsRequest
{
    /**
     * Any logged-in operator may print; the route requires auth.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            ...$this->fileRules(),
            // Or images found with "Buscar imagen", printed as photos.
            'files' => ['required_without:pixabay', 'array', 'max:'.self::MAX_FILES],
            'pixabay' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'pixabay.*' => ['integer', 'distinct'],
            'printer_id' => ['required', 'integer', Rule::exists('printers', 'id')
                ->where('status', PrinterStatus::Active->value)
                ->whereIn('location_id', app(Business::class)->locations()->pluck('id')->all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            ...$this->fileMessages(),
            'printer_id.exists' => 'Elige una impresora activa.',
            'files.required_without' => 'Elige un archivo o tus fotos, o busca una imagen.',
            'pixabay.max' => 'Elige máximo '.self::MAX_FILES.' imágenes a la vez.',
        ];
    }

    /** @var list<string> */
    private array $downloaded = [];

    /**
     * Downloaded images are deleted once the sheets are made.
     */
    public function preparedUpload(UploadPreparer $preparer): PreparedUpload
    {
        try {
            return parent::preparedUpload($preparer);
        } finally {
            File::delete($this->downloaded);
            $this->downloaded = [];
        }
    }

    /**
     * Uploaded files plus the images chosen in "Buscar imagen".
     *
     * @return non-empty-list<UploadedFile>
     */
    protected function uploads(): array
    {
        $uploads = array_values($this->file('files') ?? []);
        $ids = array_map(intval(...), (array) $this->input('pixabay', []));
        if (count($uploads) + count($ids) > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => 'Elige máximo '.self::MAX_FILES.' fotos o imágenes a la vez.']);
        }

        $pixabay = app(PixabayClient::class);
        foreach ($ids as $id) {
            $image = $pixabay->download($id);
            $this->downloaded[] = $image['path'];
            $uploads[] = new UploadedFile($image['path'], $image['name'], 'image/jpeg', null, true);
        }

        return $uploads;
    }

    public function printer(): Printer
    {
        return Printer::findOrFail($this->integer('printer_id'));
    }

    protected function supportsColor(): bool
    {
        return $this->printer()->supports_color;
    }

    protected function supportsDuplex(): bool
    {
        return $this->printer()->supports_duplex;
    }
}
