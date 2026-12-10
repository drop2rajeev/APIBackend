<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Traits\ApiResponses;
use App\Traits\UsesHandlers;
use Illuminate\Http\Request;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Parent of every controller: the response helpers, $this->authUser and the handlers.
 */
abstract class Controller
{
    use ApiResponses, UsesHandlers;

    /** Whether the person holds the level in the area of the URL's business, for a rule finer than the route's (backdating needs Approve). */
    protected function canInBusiness(Request $request, int $businessId, string $area, string $level): bool
    {
        return $this->permissionHandler->can($request->attributes->get('access')[$businessId] ?? null, $area, $level);
    }

    /** Whether the person sees money data (cost, margin, stock value) in the URL's business; the workplace middleware put the access map on the request. */
    protected function canSeeMoney(Request $request, int $businessId): bool
    {
        return $this->permissionHandler->canSeeMoney($request->attributes->get('access')[$businessId] ?? null);
    }
}
