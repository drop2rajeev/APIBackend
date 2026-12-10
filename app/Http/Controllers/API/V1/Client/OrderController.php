<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\OrderRequest;
use App\Services\Client\OrderService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → sale counter (hold / confirm) and the Orders pages (routes/client.php).
 */
final class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orderService) {}

    public function index(OrderRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->orderService->listOrders($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Orders', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the orders.');
        }
    }

    public function formOptions(int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->orderService->formOptions($business), 'Sale form options');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the form.');
        }
    }

    public function show(OrderRequest $request, int $business, int $order): JsonResponse
    {
        try {
            return $this->respondSuccess($this->orderService->showOrder($business, $order, $this->canSeeMoney($request, $business)), 'Order');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the order.');
        }
    }

    /** 201 for a new bill, 200 when a retry found the first one. */
    public function store(OrderRequest $request, int $business): JsonResponse
    {
        try {
            $result = $this->orderService->createOrder(
                $business,
                $request->validated(),
                $this->canSeeMoney($request, $business),
                $this->canInBusiness($request, $business, 'sales', 'approve'),
            );
            $message = $result['order']['status'] === 'confirmed' ? 'Order confirmed.' : 'Bill held.';

            return $result['is_new'] ? $this->respondCreated($result['order'], $message) : $this->respondSuccess($result['order'], 'Already saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the bill.');
        }
    }

    public function update(OrderRequest $request, int $business, int $order): JsonResponse
    {
        try {
            $result = $this->orderService->updateOrder(
                $business,
                $order,
                $request->validated(),
                $this->canSeeMoney($request, $business),
                $this->canInBusiness($request, $business, 'sales', 'approve'),
            );

            return $this->respondSuccess($result, $result['status'] === 'confirmed' ? 'Order confirmed.' : 'Bill saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the bill.');
        }
    }

    public function cancel(OrderRequest $request, int $business, int $order): JsonResponse
    {
        try {
            $result = $this->orderService->cancelOrder(
                $business,
                $order,
                $this->canInBusiness($request, $business, 'sales', 'approve'),
                $this->canInBusiness($request, $business, 'orders', 'approve'),
                $this->canSeeMoney($request, $business),
            );

            return $this->respondSuccess($result, 'Order cancelled.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not cancel the order.');
        }
    }
}
