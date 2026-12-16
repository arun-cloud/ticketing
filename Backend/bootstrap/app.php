<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
->withMiddleware(function (Middleware $middleware): void {
    $middleware->append(\App\Http\Middleware\CorsMiddleware::class);

    $middleware->statefulApi();

    // Reject suspended accounts on every API request.
    $middleware->appendToGroup('api', \App\Http\Middleware\EnsureAccountActive::class);

    // License gate (disable, never destroy). No-op unless LICENSE_ENFORCE=true.
    $middleware->appendToGroup('api', \App\Http\Middleware\EnsureLicensed::class);

    $middleware->alias([
        'chatbot.apikey' => \App\Http\Middleware\ApiKeyMiddleware::class,
        'request.locale' => \App\Http\Middleware\SetRequestLocale::class,
    ]);
})
    ->withExceptions(function (Exceptions $exceptions): void {
        // API errors are always JSON (never an HTML error page), even if a client
        // forgets the Accept header, so the frontends can show a proper message.
        $exceptions->shouldRenderJsonWhen(
            fn (\Illuminate\Http\Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // A feature-coupled license check failed: respond 423 Locked, never an
        // HTML 500. Disable, never destroy.
        $exceptions->render(function (\App\Modules\Licensing\LicenseException $e) {
            return response()->json([
                'error' => [
                    'code' => 'service_unavailable',
                    'message' => __('This system is currently unavailable. Please contact the system administrator.'),
                ],
            ], 423);
        });
    })->create();
