<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\MediaRejected;
use App\Http\Controllers\Controller;
use App\Models\BankImage;
use App\Models\ImageSearch;
use App\Services\Bank\BankCurator;
use App\Services\Images\ImageBank;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Superadmin: one image of the bank, and the ones uploaded by hand.
 */
class BankImageController extends Controller
{
    private const TAGS = ['required', 'string', 'max:1000'];

    private const KIND = ['required', 'in:photo,illustration'];

    private const ASKED_AS = ['nullable', 'string', 'max:1000'];

    public function __construct(private BankCurator $curator) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['file', 'max:'.config('printing.max_upload_kb')],
            'tags' => self::TAGS,
            'asked_as' => self::ASKED_AS,
            'kind' => self::KIND,
        ], attributes: ['files' => 'imágenes', 'tags' => 'etiquetas']);

        $added = 0;
        $failed = [];
        foreach ($validated['files'] as $file) {
            try {
                $this->curator->addImage((string) $file->getContent(), $validated['tags'], $validated['kind'], self::lines($validated['asked_as'] ?? null));
                $added++;
            } catch (MediaRejected) {
                $failed[] = $file->getClientOriginalName();
            }
        }
        if ($failed !== []) {
            throw ValidationException::withMessages(['files' => 'No se pudo abrir: '.implode(', ', $failed).'.'.($added > 0 ? " Las demás ({$added}) sí se guardaron." : '')]);
        }

        return redirect()->route('admin.bank.index')->with('status', $added === 1 ? 'Imagen agregada al banco.' : "{$added} imágenes agregadas al banco.");
    }

    public function edit(Request $request, BankImage $bankImage): View
    {
        $bankImage->loadCount('uses');

        return view('admin.bank.image', [
            'image' => $bankImage,
            // From the suggestions: the way it is asked for, ready to confirm.
            'suggestion' => $request->boolean('sheet') && $bankImage->asked_as === null ? $bankImage->mostAskedAs() : null,
            'searches' => ImageSearch::query()->whereJsonContains('bank_image_ids', $bankImage->id)->get(),
            'next' => BankImage::query()->whereNull('hidden_at')->whereNull('reviewed_at')->where('id', '<', $bankImage->id)->orderByDesc('id')->first(),
        ]);
    }

    public function update(Request $request, BankImage $bankImage): RedirectResponse
    {
        $validated = $request->validate([
            'tags' => self::TAGS,
            'asked_as' => self::ASKED_AS,
            'kind' => self::KIND,
            'file' => ['nullable', 'file', 'max:'.config('printing.max_upload_kb')],
        ], attributes: ['file' => 'imagen', 'tags' => 'etiquetas']);

        $file = $validated['file'] ?? null;
        if ($file instanceof UploadedFile) {
            try {
                $this->curator->replaceImage($bankImage, (string) $file->getContent());
            } catch (MediaRejected) {
                throw ValidationException::withMessages(['file' => 'No se pudo abrir esa imagen. Prueba con una JPG o PNG.']);
            }
        }
        $this->curator->describeImage($bankImage, $validated['tags'], $validated['kind'], self::lines($validated['asked_as'] ?? null));

        return back()->with('status', $file !== null ? 'Imagen reemplazada.' : 'Cambios guardados.');
    }

    /**
     * One way of asking per line, without those that say nothing ("una imagen").
     */
    private static function lines(?string $text): ?string
    {
        $lines = array_filter(array_map(trim(...), preg_split('/\R/u', (string) $text) ?: []), fn (string $line): bool => ImageBank::words($line) !== []);

        return $lines === [] ? null : implode("\n", array_unique($lines));
    }

    public function file(BankImage $bankImage, string $size): StreamedResponse
    {
        return Storage::disk(config('printing.disk'))->response($size === 'thumb' ? $bankImage->thumb_path : $bankImage->path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }
}
