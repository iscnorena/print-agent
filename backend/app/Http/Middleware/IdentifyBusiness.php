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
        $business = Business::resolveFromHost($request->getHost());

        if ($business !== null) {
            app()->instance(Business::class, $business);
        }
        View::share('business', $business);

        return $next($request);
    }
}
