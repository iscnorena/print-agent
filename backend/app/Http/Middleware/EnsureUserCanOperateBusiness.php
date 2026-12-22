<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Models\User;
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

        return $user->isCashier() ? $this->forCashier($request, $next, $business) : $next($request);
    }

    /**
     * A cashier's account first chooses its PIN, and then only opens the menus the shop turned on. Any other page takes it to its first one.
     */
    private function forCashier(Request $request, Closure $next, Business $business): Response
    {
        $user = $request->user();
        if ($request->session()->get(User::PIN_SESSION_KEY, $user->pinMark()) !== $user->pinMark()) {
            return $this->switchAccount($request, 'Tu PIN cambió. Entra con el nuevo.');
        }
        $request->session()->put(User::PIN_SESSION_KEY, $user->pinMark());

        $route = (string) $request->route()?->getName();
        if ($user->must_change_pin) {
            if (in_array($route, ['operator.print-jobs.pin', 'operator.print-jobs.pin.update'], true)) {
                return $next($request);
            }
            abort_if(! $request->isMethod('GET') || $request->expectsJson(), 403, 'Primero elige tu PIN.');

            return redirect()->route('operator.print-jobs.pin');
        }

        $menus = $business->cashierMenus();
        foreach ($menus as $menu) {
            if ($menu->opens($route)) {
                return $next($request);
            }
        }
        abort_if(! $request->isMethod('GET') || $request->expectsJson(), 403, 'Tu cuenta no tiene acceso a esto.');

        // Printing from "PDF" ends at the counter: what it says is kept for the page they do have.
        $request->session()->reflash();

        return redirect()->route($menus[0]->route());
    }
}
