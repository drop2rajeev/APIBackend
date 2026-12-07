<?php

declare(strict_types=1);

namespace App\Traits;

use App\Handlers\NotifyHandler;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Read-only shortcuts to the signed-in person and the handlers; each handler adds one property here when it is built.
 */
trait UsesHandlers
{
    /** The Sanctum token's owner (an Admin or a User); null when not signed in. The guard keeps it for the request, so no second query. */
    public ?Authenticatable $authUser {
        get => auth('sanctum')->user();
    }

    /** Handlers are #[Singleton]: every read returns the same instance. */
    public NotifyHandler $notifyHandler {
        get => app(NotifyHandler::class);
    }
}
