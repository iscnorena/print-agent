<?php

use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\EnsureUserCanOperateBusiness;
use App\Http\Middleware\IdentifyBusiness;
use App\Http\Middleware\RequireBusiness;
use App\Http\Middleware\RequireCentralDomain;
use App\Models\Business;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Tunnels (ngrok, Cloudflare) run on this machine and forward HTTPS as
        // plain HTTP; trusting only local proxies keeps https:// links working
        // without letting clients spoof their IP to dodge rate limits.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        // Before route model binding, which scopes {printJob} to the current business.
        $middleware->web(prepend: [IdentifyBusiness::class]);
        $middleware->alias([
            'business' => RequireBusiness::class,
            'central' => RequireCentralDomain::class,
            'operates' => EnsureUserCanOperateBusiness::class,
            'superadmin' => EnsureSuperadmin::class,
        ]);

        // Someone already logged in who opens /login goes to their own page. Laravel's default is "/", which is the customers' page on a business's host.
        $middleware->redirectUsersTo(fn (): string => route(app()->bound(Business::class) ? 'operator.print-jobs.index' : 'admin.businesses.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
