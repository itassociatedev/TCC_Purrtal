<?php

use App\Http\Middleware\AdminACLMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ManpowerReqRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// Application bootstrap and middleware setup

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [
            \App\Http\Middleware\CompressResponse::class,
        ], append: [
            HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\SaveOnce::class,
        ]);

        $middleware->alias([
            'role' => ManpowerReqRole::class,
            'admin_acl' => AdminACLMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A form keeps what was typed and says what to do, instead of a plain "429" page over it.
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e, \Illuminate\Http\Request $request) {
            if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
                $seconds = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60));

                return back()->withErrors(['request' => "Too many tries in a short time. Wait {$seconds} seconds, then send it again. Nothing was lost."]);
            }
        });
    })->create();
