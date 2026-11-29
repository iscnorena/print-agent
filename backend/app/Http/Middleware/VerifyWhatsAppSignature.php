<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only Meta may post to the webhook: the body must carry a valid
 * X-Hub-Signature-256 made with the app secret.
 */
class VerifyWhatsAppSignature
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('whatsapp.app_secret');

        if ($secret === '') {
            // Only for trying the webhook locally before Meta is set up.
            if (app()->isLocal()) {
                logger()->warning('WhatsApp: WHATSAPP_APP_SECRET is empty, signature NOT checked (local only).');

                return $next($request);
            }

            logger()->critical('WhatsApp: WHATSAPP_APP_SECRET is not set; rejecting webhook.');
            abort(500);
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            logger()->warning('WhatsApp: invalid webhook signature', ['ip' => $request->ip()]);
            abort(401);
        }

        return $next($request);
    }
}
