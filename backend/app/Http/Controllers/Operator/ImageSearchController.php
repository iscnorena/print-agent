<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Models\BankImage;
use App\Models\Business;
use App\Services\Images\ImageBank;
use App\Services\Images\ImageChoice;
use App\Services\Images\PixabayClient;
use App\Services\Images\PixabayUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Buscar imagen" at the counter: the bank first, then free images from Pixabay.
 */
class ImageSearchController extends Controller
{
    public function index(Request $request, Business $business, ImageBank $bank): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'max:100'],
            'type' => ['nullable', 'in:'.implode(',', array_keys(PixabayClient::TYPES))],
            'exclude' => ['nullable', 'array', 'max:200'],
            'exclude.*' => ['string', 'regex:/^[bpw]\d+$/'],
        ]);

        try {
            $choices = $bank->search($business, $validated['q'], $validated['type'] ?? 'illustration', $validated['exclude'] ?? []);
        } catch (PixabayUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['results' => array_map(fn (ImageChoice $choice): array => [
            'key' => $choice->key,
            'thumb' => $choice->bank !== null ? route('operator.print-jobs.images.thumb', $choice->bank) : $choice->hit['thumb'],
            'tags' => $choice->tags,
            'uses' => $choice->recentUses,
        ], $choices)]);
    }

    /**
     * The small copy of a bank image.
     */
    public function thumb(BankImage $bankImage): StreamedResponse
    {
        return Storage::disk(config('printing.disk'))->response($bankImage->thumb_path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
