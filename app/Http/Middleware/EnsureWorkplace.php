<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Traits\UsesHandlers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client routes: the sign-in must be tied to a client the person still works in (owner / partner / employee); the access map comes from the cache.
 */
final class EnsureWorkplace
{
    use UsesHandlers;

    public const MODE_SETUP = 'setup';

    public const MODE_OWNER = 'owner';

    public const MODE_PARTNER = 'partner';

    /**
     * No rule: anyone working in the client; setup: no workplace yet, or the person's own (onboarding); owner: only the account owner;
     * partner: the owner, or a partner of the URL's {business} (of any business when the URL names none);
     * an area + level (workplace:staff,edit): that access in the {business} of the URL, or in any business when the URL names none.
     *
     * @throws ApiException 403 (the app sends "Choose where to work" ones back to that page), 404 for a business outside the workplace
     */
    public function handle(Request $request, Closure $next, ?string $rule = null, ?string $level = null): Response
    {
        $user = $request->user();
        $clientId = $user->currentAccessToken()->bound_client_id;

        if ($clientId === null) {
            if ($rule === self::MODE_SETUP) {
                return $next($request);
            }

            throw new ApiException('Choose where to work first.', 403);
        }

        $access = $this->permissionHandler->forClient($user, $clientId);
        if ($access === []) {
            throw new ApiException('You no longer have access to this account.', 403);
        }

        // The owner holds "owner" in every business of the client, so the first one tells.
        $isOwner = reset($access)['role'] === 'owner';
        $isOwnerRule = $rule === self::MODE_SETUP || $rule === self::MODE_OWNER;

        if ($isOwnerRule && ! $isOwner) {
            throw new ApiException('Only the account owner can do this.', 403);
        }

        if ($rule === self::MODE_PARTNER && ! $isOwner) {
            $this->assertPartner($request, $access);
        }

        if ($level !== null) {
            $this->assertArea($request, $access, $rule, $level);
        }

        $request->attributes->set('client_id', $clientId);
        $request->attributes->set('access', $access);

        return $next($request);
    }

    /** @param array<int, array{role: string, areas: array<string, string>, money: bool}> $access */
    private function assertPartner(Request $request, array $access): void
    {
        $businessId = $request->route('business');

        if ($businessId !== null) {
            // A business outside this workplace answers exactly like a missing one.
            $businessAccess = $access[(int) $businessId] ?? throw new ApiException('No Record Found', 404);
            $isPartner = $businessAccess['role'] === 'partner';
        } else {
            $isPartner = array_any($access, static fn (array $businessAccess): bool => $businessAccess['role'] === 'partner');
        }

        if (! $isPartner) {
            throw new ApiException('Only the owner and partners can see this.', 403);
        }
    }

    /** @param array<int, array{role: string, areas: array<string, string>, money: bool}> $access */
    private function assertArea(Request $request, array $access, string $area, string $level): void
    {
        $businessId = $request->route('business');

        if ($businessId === null) {
            $reachesSomewhere = array_any($access, fn (array $businessAccess): bool => $this->permissionHandler->can($businessAccess, $area, $level));
            if (! $reachesSomewhere) {
                throw new ApiException('You do not have access to this.', 403);
            }

            return;
        }

        // A business outside this workplace answers exactly like a missing one.
        $businessAccess = $access[(int) $businessId] ?? throw new ApiException('No Record Found', 404);

        if (! $this->permissionHandler->can($businessAccess, $area, $level)) {
            throw new ApiException('You do not have access to this.', 403);
        }
    }
}
