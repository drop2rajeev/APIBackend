<?php

namespace App\Providers;

use App\Database\CaseInsensitiveQueryBuilder;
use DateInterval;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // First: the pgsql resolver must be in place before any connection is opened.
        CaseInsensitiveQueryBuilder::install();
        // Only /oauth/token is served (refresh + client credentials); the authorize and device-code screens need tables this app does not create.
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Same idle limit as the admin session (SESSION_LIFETIME, minutes): short access tokens, refresh tokens that die after that much inactivity.
        // Every refresh issues a new refresh token, so an active app is never logged out; an idle one must log in again.
        $idleMinutes = (int) config('session.lifetime');
        Passport::tokensExpireIn(new DateInterval('PT' . min(15, $idleMinutes) . 'M'));
        Passport::refreshTokensExpireIn(new DateInterval("PT{$idleMinutes}M"));
        Passport::personalAccessTokensExpireIn(new DateInterval("PT{$idleMinutes}M"));
        Auth::provider('active-admins', static fn ($app, array $config) => (new EloquentUserProvider($app['hash'], $config['model']))
            ->withQuery(static fn ($query) => $query->where('is_active', true)));

        Route::post('oauth/token', [AccessTokenController::class, 'issueToken'])->middleware(config('passport.middleware'))->name('passport.token');

        // Password grant stays off: /oauth/token would skip the business code, lockout, is_active and client binding; tokens come only from /api/v1/auth/login.
    }
}
