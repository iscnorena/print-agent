<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Services\Images\PixabayClient;
use App\Services\Images\PixabayUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Buscar imagen" at the counter: a few free images from Pixabay to print.
 */
class ImageSearchController extends Controller
{
    public function index(Request $request, PixabayClient $pixabay): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'max:100'],
            'tipo' => ['nullable', 'in:'.implode(',', array_keys(PixabayClient::TYPES))],
        ]);

        try {
            return response()->json(['results' => $pixabay->search($validated['q'], $validated['tipo'] ?? 'ilustracion')]);
        } catch (PixabayUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }
}
