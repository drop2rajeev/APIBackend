<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\CommissionRequest;
use App\Services\Client\CommissionService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Commissions page and the commission card of an order; money viewers only (routes/client.php).
 */
final class CommissionController extends Controller
{
    public function __construct(private readonly CommissionService $commissionService) {}

    public function index(CommissionRequest $request, int $business): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);
            $page = $this->commissionService->listCommissions($business, $request->validated());

            return $this->respondSuccess($page['rows'], 'Commissions', meta: ['totals' => $page['totals'], 'next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the commissions.');
        }
    }

    public function update(CommissionRequest $request, int $business, int $order): JsonResponse
    {
        try {
            return $this->respondSuccess($this->commissionService->setCommission($business, $order, $request->validated()), 'Commission saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the commission.');
        }
    }

    public function destroy(int $business, int $order): JsonResponse
    {
        try {
            $this->commissionService->removeCommission($business, $order);

            return $this->respondSuccess(null, 'Commission removed.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not remove the commission.');
        }
    }

    public function pay(CommissionRequest $request, int $business): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);

            return $this->respondSuccess($this->commissionService->payCommissions($business, $request->validated()), 'Commission paid.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not pay the commission.');
        }
    }

    /** Commissions are money data: without money access the whole page is closed. */
    private function assertMoney(CommissionRequest $request, int $business): void
    {
        if (! $this->canSeeMoney($request, $business)) {
            throw new ApiException('Commissions are only for people who can see money.', 403);
        }
    }
}
