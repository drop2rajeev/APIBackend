<?php

declare(strict_types=1);

namespace App\Providers;

use App\Exceptions\ApiException;
use App\Models\PersonalAccessToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

/**
 * @author  Rajeev Gupta
 *
 * @purpose App-wide boot: the Sanctum token model and every named rate limit the routes use.
 */
class AppServiceProvider extends ServiceProvider
{
    /** Requests a minute per IP and endpoint; per-email locks live in AuthService, these stop one network trying many emails. */
    private const PER_IP_PER_MINUTE = [
        'auth-login' => 20,
        'auth-email' => 10,
        'auth-social' => 20,
        'auth-page' => 60,
        'auth-verify' => 6,
        'webhooks' => 120,
    ];

    /** Refreshes a minute per sign-in, so devices sharing one network never block each other. */
    private const REFRESH_PER_MINUTE = 10;

    /** Workplace switches per user a minute: each one issues a new token pair. */
    private const WORKPLACE_PER_MINUTE = 20;

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        foreach (self::PER_IP_PER_MINUTE as $name => $perMinute) {
            // Keyed by route name too, so each endpoint (and admin vs user) has its own count.
            RateLimiter::for($name, static fn (Request $request): Limit => Limit::perMinute($perMinute)
                ->by($request->route()?->getName().'|'.$request->ip())
                ->response(self::tooMany('Too many requests from your network')));
        }

        // Runs after auth:sanctum, so the refresh token's id is known.
        RateLimiter::for('auth-refresh', static fn (Request $request): Limit => Limit::perMinute(self::REFRESH_PER_MINUTE)
            ->by('token|'.($request->user()?->currentAccessToken()?->getKey() ?? $request->ip()))
            ->response(self::tooMany('Too many requests for this sign-in')));

        RateLimiter::for('auth-workplace', static fn (Request $request): Limit => Limit::perMinute(self::WORKPLACE_PER_MINUTE)
            ->by('workplace|'.($request->user()?->getKey() ?? $request->ip()))
            ->response(self::tooMany('Too many workplace switches')));
    }

    /** The 429 as an ApiException, so it gets the app's response format and names its wait. */
    private static function tooMany(string $message): callable
    {
        // Laravel calls it with (request, headers); only the headers are needed.
        return static fn (mixed ...$arguments): never => throw new ApiException(
            $message.'. Try again in '.waitText((int) ($arguments[1]['Retry-After'] ?? 60)).'.',
            429,
            $arguments[1] ?? [],
        );
    }
}
