<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Traits\ApiResponses;

/**
 * @author  Rajeev Prakash
 * @purpose Base API controller; every controller answers through ApiResponses.
 */
abstract class Controller
{
    use ApiResponses;
}
