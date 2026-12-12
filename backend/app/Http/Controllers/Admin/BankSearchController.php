<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankImage;
use App\Models\ImageSearch;
use App\Services\Bank\BankIndex;
use App\Services\Images\ImageBank;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Superadmin: which images the bot shows first for a topic.
 */
class BankSearchController extends Controller
{
    private const CANDIDATES = 48;

    public function store(Request $request): RedirectResponse
    {
        $topic = ImageBank::topic($request->validate(['topic' => ['required', 'string', 'max:100']], attributes: ['topic' => 'tema'])['topic']);
        $words = ImageBank::words($topic);
        if ($words === []) {
            throw ValidationException::withMessages(['topic' => 'Escribe el tema, por ejemplo: contaminación ambiental.']);
        }
        $search = ImageSearch::query()->firstOrCreate(['words' => ImageBank::searchKey($words), 'type' => 'all'], ['label' => $topic, 'bank_image_ids' => []]);

        return redirect()->route('admin.bank.searches.edit', $search);
    }

    public function edit(Request $request, ImageSearch $imageSearch, BankIndex $index): View
    {
        $search = trim($request->string('q')->toString()) ?: (string) ($imageSearch->label ?? $imageSearch->words);
        $candidates = BankImage::query()->select('bank_images.*')->whereNull('hidden_at')->whereNotIn('bank_images.id', $imageSearch->bank_image_ids);
        $candidates = $index->apply($candidates, BankIndex::IMAGE, $search) ? $candidates->orderBy('found.score')->limit(self::CANDIDATES)->get() : collect();
        $images = BankImage::query()->findMany($imageSearch->bank_image_ids)->keyBy('id');

        return view($request->header('X-Results') !== null ? 'admin.bank.candidates' : 'admin.bank.search', [
            'topic' => $imageSearch,
            'chosen' => collect($imageSearch->bank_image_ids)->map(fn (int $id): ?BankImage => $images[$id] ?? null)->filter(),
            'candidates' => $candidates,
            'search' => $search,
        ]);
    }

    public function update(Request $request, ImageSearch $imageSearch): RedirectResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.ImageBank::RESULTS],
            'ids.*' => ['integer', 'distinct', Rule::exists('bank_images', 'id')->whereNull('hidden_at')],
        ], [
            'ids.required' => 'Elige por lo menos una imagen.',
            'ids.max' => 'Elige '.ImageBank::RESULTS.' imágenes como máximo.',
            'ids.*.exists' => 'Una de esas imágenes está oculta. Quítala o vuélvela a mostrar.',
        ])['ids'];
        $imageSearch->update(['bank_image_ids' => array_map(intval(...), $ids), 'edited_at' => now()]);

        return redirect()->route('admin.bank.index', ['kind' => 'searches'])->with('status', 'Listo: esas imágenes salen primero en ese tema.');
    }

    /**
     * The images stay; the next customer's search is made from scratch.
     */
    public function destroy(ImageSearch $imageSearch): RedirectResponse
    {
        $imageSearch->delete();

        return redirect()->route('admin.bank.index', ['kind' => 'searches'])->with('status', 'Tema quitado. La próxima vez se busca desde cero.');
    }
}
