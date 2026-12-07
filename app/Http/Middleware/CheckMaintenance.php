<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Traits\UsesHandlers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author  Rajeev Prakash
 * @purpose API maintenance switch (APP_SETTINGS.maintenance): 503 for every app except the allowed ones; the admin panel is never blocked.
 */
final class CheckMaintenance
{
    use UsesHandlers;

    public function handle(Request $request, Closure $next): Response
    {
        $maintenance = (array) $this->systemConfig->setting('APP_SETTINGS', 'maintenance', []);
        $endsAt = filled($maintenance['ends_at'] ?? null) ? Carbon::parse($maintenance['ends_at']) : null;

        // A passed ends_at switches maintenance off by itself, so no scheduler is needed.
        if (! ($maintenance['enabled'] ?? false) || $endsAt?->isPast() || $this->allowedApp($request, (array) ($maintenance['allow_app_ids'] ?? []))) {
            return $next($request);
        }

        $retryAfter = (int) ($maintenance['retry_after'] ?? 0) ?: ($endsAt ? (int) now()->diffInSeconds($endsAt) : 0);

        return response()->json([
            'message' => $maintenance['message'] ?? 'We are down for maintenance. Please try again shortly.',
            'data' => ['retry_after' => $retryAfter ?: null, 'ends_at' => $endsAt?->toIso8601String()],
        ], 503, $retryAfter ? ['Retry-After' => $retryAfter] : []);
    }

    /** Only resolved while maintenance is on: a bearer token is validated by the passport guard; client_id is trusted only on /oauth/token, where Passport then authenticates that client. */
    private function allowedApp(Request $request, array $allowed): bool
    {
        if ($allowed === []) {
            return false;
        }

        $clientId = match (true) {
            $request->bearerToken() !== null => auth('api')->client()?->getKey(),
            $request->routeIs('passport.token') => $request->input('client_id'),
            default => null,
        };

        return in_array((string) $clientId, array_map('strval', $allowed), true);
    }
}
