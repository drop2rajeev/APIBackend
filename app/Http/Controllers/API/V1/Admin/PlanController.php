<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanRequest;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Admin panel → Plans & prices: list, add, edit and on / off sale (routes/admin.php).
 */
final class PlanController extends Controller
{
    public function __construct(private readonly PlanService $planService) {}

    public function index(): JsonResponse
    {
        return $this->respondSuccess($this->planService->listForAdmin(), 'Plans & prices');
    }

    public function store(PlanRequest $request): JsonResponse
    {
        try {
            return $this->respondCreated($this->planService->createPaidPlan($request->validated()), 'Plan added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the plan.');
        }
    }

    public function update(PlanRequest $request, int $plan): JsonResponse
    {
        try {
            return $this->respondSuccess($this->planService->updatePlan($plan, $request->validated()), 'Plan saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the plan.');
        }
    }

    public function changeSaleStatus(PlanRequest $request, int $plan): JsonResponse
    {
        try {
            $isActive = $request->boolean('is_active');

            return $this->respondSuccess($this->planService->changeSaleStatus($plan, $isActive), $isActive ? 'Plan is on sale.' : 'Plan is off sale.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not change the plan.');
        }
    }

    public function destroy(PlanRequest $request, int $plan): JsonResponse
    {
        try {
            $this->planService->deletePlan($plan);

            return $this->respondSuccess(null, 'Plan deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete the plan.');
        }
    }
}
