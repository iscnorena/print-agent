<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform pages. Someone logged in with another account (an operator from an
 * older session) is logged out and sent to the login form, instead of a dead-end 403.
 */
class EnsureSuperadmin
{
    use SwitchesAccount;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isSuperadmin()) {
            return $this->switchAccount($request, 'Entra con una cuenta de superadmin.');
        }

        return $next($request);
    }
}
