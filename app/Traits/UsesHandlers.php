<?php

declare(strict_types=1);

namespace App\Traits;

use App\Handlers\NotifyHandler;
use App\Handlers\PaymentGatewayHandler;
use App\Handlers\PermissionHandler;
use App\Handlers\TemplateHandler;
use App\Models\Admin;
use App\Models\User;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Read-only shortcuts to the signed-in person and the handlers; each handler adds one property here when it is built.
 */
trait UsesHandlers
{
    /** The Sanctum token's owner (an Admin or a User); null when not signed in. The guard keeps it for the request, so no second query. */
    public Admin|User|null $authUser {
        get => auth('sanctum')->user();
    }

    /** Handlers are #[Singleton]: every read returns the same instance. */
    public PermissionHandler $permissionHandler {
        get => app(PermissionHandler::class);
    }

    public NotifyHandler $notifyHandler {
        get => app(NotifyHandler::class);
    }

    public TemplateHandler $templateHandler {
        get => app(TemplateHandler::class);
    }

    public PaymentGatewayHandler $paymentGatewayHandler {
        get => app(PaymentGatewayHandler::class);
    }
}
