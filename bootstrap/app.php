<?php

use App\Exceptions\ExceptionHandler;
use App\Http\Middleware\CheckMaintenance;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        // One route file per portal; client and employee need a Passport token and a verified email.
        then: function (): void {
            Route::middleware('web')->prefix('admin')->name('admin.')->group(base_path('routes/admin.php'));
            Route::middleware(['api', 'auth:api', 'verified'])->prefix('api/v1/client')->name('client.')->group(base_path('routes/client.php'));
            Route::middleware(['api', 'auth:api', 'verified'])->prefix('api/v1/employee')->name('employee.')->group(base_path('routes/employee.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Cloudflare → nginx → app: trust only the local proxy, so request IPs (throttles, audit log) are the real client's.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '127.0.0.1'));
        $middleware->append(SecurityHeaders::class);
        // Maintenance runs before auth so a 503 costs one cached config read.
        $middleware->api(prepend: [ForceJsonResponse::class, CheckMaintenance::class]);
        // Only the admin panel redirects; API guests get a 401 JSON instead.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.login') : null);
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.dashboard') : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportDuplicates();
        $exceptions->report(fn (Throwable $e) => app(ExceptionHandler::class)->report($e));
        $exceptions->render(fn (Throwable $e, Request $request) => app(ExceptionHandler::class)->render($e, $request));
    })->create();
