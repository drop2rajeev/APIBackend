<?php

use App\Exceptions\ExceptionHandler;
use App\Http\Middleware\EnsureWorkplace;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Webhooks keep a fixed /webhooks URL on the stateless "api" group, outside the /api prefix.
        then: function (): void {
            Route::middleware('api')->prefix('webhooks')->name('webhooks.')->group(base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Token abilities: "admin" / "user" = access token of that portal, "admin-refresh" / "user-refresh" = refresh token.
        // workplace:setup / workplace (staff) / workplace:owner = which client sign-ins reach a client route.
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'workplace' => EnsureWorkplace::class,
        ]);
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API only: every error is JSON, built by App\Exceptions\ExceptionHandler.
        $exceptions->shouldRenderJsonWhen(fn (): bool => true);
        $exceptions->render(fn (Throwable $exception, Request $request) => app(ExceptionHandler::class)->handle($exception, $request));
    })->create();
