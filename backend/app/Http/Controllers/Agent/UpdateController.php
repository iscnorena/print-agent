<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Services\Agent\AgentPackage;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The agent's updater asks for the newest version and downloads it.
 */
class UpdateController extends Controller
{
    public function show(AgentPackage $package): JsonResponse
    {
        abort_unless($package->available(), 404);
        $zip = $package->zip();

        return response()->json([
            'version' => $package->version(),
            'sha256' => hash_file('sha256', $zip),
            'size' => filesize($zip),
        ]);
    }

    public function package(AgentPackage $package): BinaryFileResponse
    {
        abort_unless($package->available(), 404);

        return response()->download($package->zip(), 'agente-impresion.zip', ['Content-Type' => 'application/zip']);
    }
}
