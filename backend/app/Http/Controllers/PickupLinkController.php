<?php

namespace App\Http\Controllers;

use App\Enums\QrSource;
use App\Models\Business;
use App\Models\QrScan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link in a shop's own QR when another shop's bot serves it: counts the scan
 * and opens that bot's chat already saying the customer picks up at this shop.
 */
class PickupLinkController extends Controller
{
    public function __invoke(Request $request, Business $business, string $shop): RedirectResponse
    {
        $target = Business::query()
            ->where('is_active', true)
            ->where('subdomain', strtolower($shop))
            ->whereNotNull('host_business_id')
            ->where(fn ($query) => $query->where('host_business_id', $business->id)->orWhere('id', $business->id))
            ->first();
        $chat = $target?->botChatLink();
        if ($chat === null) {
            return redirect()->route('customer.uploads.create');
        }

        if ($request->isMethod('GET') && ! QrController::isRobot((string) $request->userAgent())) {
            QrScan::query()->create(['business_id' => $target->id, 'source' => QrSource::Counter]);
        }

        return redirect()->away($chat.'?text='.rawurlencode($target->pickupMessage()))->header('Cache-Control', 'no-store');
    }
}
