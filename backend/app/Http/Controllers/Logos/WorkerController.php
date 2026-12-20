<?php

namespace App\Http\Controllers\Logos;

use App\Enums\LogoRenderStatus;
use App\Http\Controllers\Controller;
use App\Models\LogoRender;
use App\Services\Logos\LogoDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * What the worker that animates logos asks for and reports. Paths and fields are in Spanish
 * because other projects serve the same ones to the same worker. It never learns who the customer is.
 */
class WorkerController extends Controller
{
    public function next(LogoDesk $desk): JsonResponse|Response
    {
        $render = $desk->take();
        if ($render === null) {
            return response()->noContent();
        }

        return response()->json([
            'id' => (string) $render->id,
            'animacion' => $render->animation->value,
            'tipo' => $render->withoutWatermark() ? 'final' : 'muestra',
            'formatos' => array_keys($render->videos()),
            'fondo' => $render->background,
            'espera' => (int) $render->created_at->diffInSeconds(now(), true),
        ]);
    }

    public function logo(int $render, LogoDesk $desk): Response
    {
        $logo = $desk->logo($this->taken($render));
        abort_if($logo === null, 404, 'File not found.');

        return response($logo, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function video(Request $request, LogoDesk $desk, int $render, string $format = 'cuadrado'): Response
    {
        $render = $this->taken($render);
        abort_unless(array_key_exists($format, $render->videos()), 404);
        $mp4 = $request->getContent();
        abort_if(strlen($mp4) > LogoDesk::MAX_VIDEO_BYTES, 413);
        abort_unless(substr($mp4, 4, 4) === 'ftyp', 422, 'Not an MP4.');
        $desk->keepVideo($render, $mp4, $format);

        return response()->noContent();
    }

    public function status(Request $request, int $render, LogoDesk $desk): Response
    {
        $data = $request->validate([
            'estado' => ['required', Rule::in(['listo', 'revisar', 'error'])],
            'mensaje' => ['nullable', 'string', 'max:2000'],
            'avisos' => ['nullable', 'array', 'max:20'],
            'avisos.*' => ['string', 'max:2000'],
        ]);
        $desk->finish(LogoRender::with(['order.business', 'order.provider'])->findOrFail($render), match ($data['estado']) {
            'listo' => LogoRenderStatus::Done,
            'revisar' => LogoRenderStatus::Review,
            'error' => LogoRenderStatus::Failed,
        }, ($data['mensaje'] ?? null) ?: (implode(' ', $data['avisos'] ?? []) ?: null));

        return response()->noContent();
    }

    /**
     * Something for the owner, such as "it is time for a server of its own".
     */
    public function notice(Request $request, LogoDesk $desk): Response
    {
        $data = $request->validate(['texto' => ['required', 'string', 'max:1000']]);
        // The worker tries again later when nobody got it.
        abort_unless($desk->notifyOwner($data['texto']), 503, 'Nobody to notify.');

        return response()->noContent();
    }

    private function taken(int $id): LogoRender
    {
        $render = LogoRender::with('order')->findOrFail($id);
        abort_unless($render->status === LogoRenderStatus::Taken, 409, 'Not being made.');

        return $render;
    }
}
