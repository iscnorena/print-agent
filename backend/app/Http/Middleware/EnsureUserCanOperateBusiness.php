<?php

namespace App\Http\Middleware;

use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps an operator of one business out of another business's counter: they
 * are logged out and asked to log in with an account of this business.
 *
 * An "Apoyo" shop's operators log in at its host's address and get their own
 * shop's counter (the route bindings give it only its own orders and jobs).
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
        $host = app(Business::class);
        $user = $request->user();

        if (! $user?->canOperate($host)) {
            return $this->switchAccount($request, 'Esta cuenta no tiene acceso a este negocio. Entra con otra.');
        }

        $business = $user->counterAt($host);
        if ($business->isNot($host)) {
            app()->instance(Business::class, $business);
            View::share('business', $business);
        }

        return $next($request);
    }
}
