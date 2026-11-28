<?php

namespace App\Http\Middleware;

use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps an operator of one business out of another business's counter: they
 * are logged out and asked to log in with an account of this business.
 */
class EnsureUserCanOperateBusiness
{
    use SwitchesAccount;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->canOperate(app(Business::class))) {
            return $this->switchAccount($request, 'Esta cuenta no tiene acceso a este negocio. Entra con otra.');
        }

        return $next($request);
    }
}
