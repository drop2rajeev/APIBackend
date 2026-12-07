<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Traits\ApiResponses;
use App\Traits\UsesHandlers;

/**
 * @author  Rajeev Prakash
 * @purpose Base controller: answers through ApiResponses; $this->otpHandler / smsHandler / notificationHandler / systemConfig through UsesHandlers.
 */
abstract class Controller
{
    use ApiResponses, UsesHandlers;
}
