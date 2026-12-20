<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the worker that animates logos by its Bearer token, good only for its own routes.
 */
class AuthenticateLogoWorker
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $hash = strtolower((string) config('logos.token_hash'));
        $token = (string) $request->bearerToken();

        // Without a token configured nobody gets in.
        if (strlen($hash) !== 64 || $token === '' || ! hash_equals($hash, hash('sha256', $token))) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
