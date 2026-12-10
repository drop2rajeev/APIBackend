<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ReturnRequest;
use App\Services\Client\ReturnService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Returns page and the Return button of an order (routes/client.php).
 */
final class ReturnController extends Controller
{
    public function __construct(private readonly ReturnService $returnService) {}

    public function index(ReturnRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->returnService->listReturns($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Returns', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the returns.');
        }
    }

    public function show(ReturnRequest $request, int $business, int $return): JsonResponse
    {
        try {
            return $this->respondSuccess($this->returnService->showReturn($business, $return, $this->canSeeMoney($request, $business)), 'Return');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the return.');
        }
    }

    public function store(ReturnRequest $request, int $business, int $order): JsonResponse
    {
        try {
            return $this->respondCreated($this->returnService->requestReturn($business, $order, $request->validated(), $this->canSeeMoney($request, $business)), 'Return requested.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not record the return.');
        }
    }

    public function approve(ReturnRequest $request, int $business, int $return): JsonResponse
    {
        try {
            return $this->respondSuccess($this->returnService->approveReturn($business, $return, $this->canSeeMoney($request, $business)), 'Return approved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not approve the return.');
        }
    }

    public function reject(ReturnRequest $request, int $business, int $return): JsonResponse
    {
        try {
            return $this->respondSuccess($this->returnService->rejectReturn($business, $return, $request->validated('remarks'), $this->canSeeMoney($request, $business)), 'Return rejected.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not reject the return.');
        }
    }

    public function receive(ReturnRequest $request, int $business, int $return): JsonResponse
    {
        try {
            return $this->respondSuccess($this->returnService->receiveReturn($business, $return, $this->canSeeMoney($request, $business)), 'Goods received back.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not receive the return.');
        }
    }

    public function refund(ReturnRequest $request, int $business, int $return): JsonResponse
    {
        try {
            return $this->respondSuccess($this->returnService->refundReturn($business, $return, $request->validated(), $this->canSeeMoney($request, $business)), 'Return refunded.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not refund the return.');
        }
    }
}
