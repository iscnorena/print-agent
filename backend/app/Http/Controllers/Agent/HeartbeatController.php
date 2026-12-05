<?php

namespace App\Http\Controllers\Agent;

use App\Enums\Paper;
use App\Http\Controllers\Controller;
use App\Models\Printer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HeartbeatController extends Controller
{
    /**
     * Mark the calling printer's agent as alive, with the papers it can switch to per
     * job and what the computer knows about the printer (on, off, out of paper…).
     */
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Printer $printer */
        $printer = $request->attributes->get('printer');
        $printer->forceFill([
            'last_seen_at' => now(),
            'papers' => array_values(array_intersect(array_column(Paper::cases(), 'value'), (array) $request->input('papers'))) ?: null,
            'printer_state' => mb_substr((string) $request->input('printer_state'), 0, 20) ?: null,
            'printer_detail' => mb_substr((string) $request->input('printer_detail'), 0, 120) ?: null,
            'agent_version' => mb_substr((string) $request->input('agent_version'), 0, 20) ?: null,
        ])->save();

        return response()->json(['server_time' => now()->toIso8601String()]);
    }
}
