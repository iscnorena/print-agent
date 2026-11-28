<?php

namespace App\Http\Middleware;

use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Works out which business the request's host belongs to. When there is one,
 * controllers behind RequireBusiness can type-hint Business to get it, and
 * every view gets $business for its name and color.
 *
 * Only the bare base domain serves the platform pages. Any other host without
 * an active business (an unknown subdomain, a deactivated business) gets a
 * "not available" page instead of falling back to the superadmin login.
 */
class IdentifyBusiness
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $host = $request->getHost();
        $business = Business::resolveFromHost($host);

        View::share('business', $business);

        if ($business !== null) {
            app()->instance(Business::class, $business);
        } elseif (! Business::isPlatformHost($host)) {
            return response()->view('business-unavailable', status: 404);
        }

        return $next($request);
    }
}
