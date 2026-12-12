<?php

namespace App\Http\Requests\Operator;

use App\Enums\Channel;
use App\Enums\PrinterStatus;
use App\Http\Requests\PrintOptionsRequest;
use App\Models\Business;
use App\Models\Printer;
use App\Services\Documents\PdfWorkspace;
use App\Services\Images\ImageBank;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
            // Or images found with "Buscar imagen", printed as photos, or the result of the PDF tools.
            'files' => ['required_without_all:images,pdf_token', 'array', 'max:'.self::MAX_FILES],
            'pdf_token' => ['nullable', 'uuid'],
            'images' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'images.*' => ['string', 'distinct', 'regex:/^[bpw]\d+$/'],
            'image_query' => ['nullable', 'string', 'max:100'],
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
            'files.required_without_all' => 'Elige un archivo o tus fotos, o busca una imagen.',
            'images.max' => 'Elige máximo '.self::MAX_FILES.' imágenes a la vez.',
        ];
    }

    /**
     * Uploaded files plus the images chosen in the image search, taken from the bank.
     *
     * @return non-empty-list<UploadedFile>
     */
    protected function uploads(): array
    {
        $uploads = array_values($this->file('files') ?? []);
        if ($this->filled('pdf_token')) {
            $workspace = app(PdfWorkspace::class);
            $business = app(Business::class);
            $path = $workspace->path($business, (string) $this->input('pdf_token'))
                ?? throw ValidationException::withMessages(['files' => 'Ese PDF ya se borró (se guardan '.PdfWorkspace::HOURS.' horas). Hazlo otra vez.']);
            $uploads[] = new UploadedFile($path, $workspace->name($business, (string) $this->input('pdf_token')), 'application/pdf', null, true);
        }
        $keys = array_values((array) $this->input('images', []));
        if (count($uploads) + count($keys) > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => 'Elige máximo '.self::MAX_FILES.' fotos o imágenes a la vez.']);
        }

        $bank = app(ImageBank::class);
        $disk = Storage::disk(config('printing.disk'));
        foreach ($keys as $key) {
            $image = $bank->take(app(Business::class), (string) $key, Channel::Web, $this->string('image_query')->toString());
            $uploads[] = new UploadedFile($disk->path($image->path), ImageBank::topic($this->string('image_query')->toString() ?: 'imagen').'.jpg', 'image/jpeg', null, true);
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
