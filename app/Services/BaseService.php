<?php

declare(strict_types=1);

namespace App\Services;

use App\Traits\UsesHandlers;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Parent of every service: $this->authUser and the handlers.
 */
abstract class BaseService
{
    use UsesHandlers;
}
