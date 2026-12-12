<?php

namespace App\Http\Controllers;

use App\Enums\QrSource;
use App\Models\Business;
use App\Models\QrScan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link inside every printed QR: counts the scan and opens the bot's chat.
 * Going through here, paper already handed out keeps working if the number changes.
 */
class QrController extends Controller
{
    public function __invoke(Request $request, Business $business, string $code): RedirectResponse
    {
        $source = QrSource::fromCode($code);
        $chat = $business->botChatLink();
        if ($source === null || $chat === null) {
            return redirect()->route('customer.uploads.create');
        }

        if ($request->isMethod('GET') && ! self::isRobot((string) $request->userAgent())) {
            QrScan::query()->create(['business_id' => $business->id, 'source' => $source]);
        }

        return redirect()->away($chat.'?text='.rawurlencode($source->message()))->header('Cache-Control', 'no-store');
    }

    /**
     * Apps that open a link only to show its preview, and search engines.
     */
    private static function isRobot(string $userAgent): bool
    {
        return $userAgent === '' || preg_match('/bot|crawl|spider|preview|facebookexternalhit|^WhatsApp|curl|python/i', $userAgent) === 1;
    }
}
