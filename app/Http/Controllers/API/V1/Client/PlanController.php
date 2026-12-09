<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Services\Client\BusinessService;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → plans on sale, with the free trial while the account has not used it (routes/client.php).
 */
final class PlanController extends Controller
{
    public function __construct(private readonly PlanService $planService, private readonly BusinessService $businessService) {}

    public function index(): JsonResponse
    {
        return $this->respondSuccess($this->planService->listForSale($this->businessService->hasUsedTrial()), 'Plans');
    }
}
