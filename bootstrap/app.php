<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\CheckFeatureFlag;
use App\Http\Middleware\EnsureUserNotSuspended;
use App\Http\Middleware\Idempotent;
use App\Http\Middleware\LimitJsonBodySize;
use App\Http\Middleware\RoleOrProfile;
use App\Http\Middleware\SecurityHeadersMiddleware;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeadersMiddleware::class);
        $middleware->append(LimitJsonBodySize::class);

        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        $middleware->alias([
            'role_or_profile' => RoleOrProfile::class,
            'admin' => AdminMiddleware::class,
            'feature' => CheckFeatureFlag::class,
            'idempotent' => Idempotent::class,
            'not_suspended' => EnsureUserNotSuspended::class,
        ]);

        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->render(function (QueryException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                Log::error('Database Query Error masked: '.$e->getMessage(), [
                    'sql' => $e->getSql(),
                    'bindings' => $e->getBindings(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'A database error occurred. Please try again later.',
                ], 500);
            }
        });
    })->create();
