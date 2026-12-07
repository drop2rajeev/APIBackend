<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Traits\ApiResponses;
use App\Traits\UsesHandlers;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Parent of every controller: the response helpers, $this->authUser and the handlers.
 */
abstract class Controller
{
    use ApiResponses, UsesHandlers;
}
