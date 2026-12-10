<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PurchaseRequest;
use App\Services\Client\PurchaseService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Purchases page: list, draft, receive, cancel (routes/client.php).
 */
final class PurchaseController extends Controller
{
    public function __construct(private readonly PurchaseService $purchaseService) {}

    public function index(PurchaseRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->purchaseService->listPurchases($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Purchases', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the purchases.');
        }
    }

    public function formOptions(int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->purchaseService->formOptions($business), 'Purchase form options');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the form.');
        }
    }

    public function show(PurchaseRequest $request, int $business, int $purchase): JsonResponse
    {
        try {
            return $this->respondSuccess($this->purchaseService->showPurchase($business, $purchase, $this->canSeeMoney($request, $business)), 'Purchase');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the purchase.');
        }
    }

    public function store(PurchaseRequest $request, int $business): JsonResponse
    {
        try {
            $purchase = $this->purchaseService->createDraft(
                $business,
                $request->validated(),
                $this->canSeeMoney($request, $business),
                $this->canInBusiness($request, $business, 'purchases', 'approve'),
            );

            return $this->respondCreated($purchase, 'Draft saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the purchase.');
        }
    }

    public function update(PurchaseRequest $request, int $business, int $purchase): JsonResponse
    {
        try {
            $saved = $this->purchaseService->updateDraft(
                $business,
                $purchase,
                $request->validated(),
                $this->canSeeMoney($request, $business),
                $this->canInBusiness($request, $business, 'purchases', 'approve'),
            );

            return $this->respondSuccess($saved, 'Draft saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the purchase.');
        }
    }

    public function receive(PurchaseRequest $request, int $business, int $purchase): JsonResponse
    {
        try {
            $received = $this->purchaseService->receivePurchase($business, $purchase, $this->canSeeMoney($request, $business));

            return $this->respondSuccess($received, 'Received into stock.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not receive the purchase.');
        }
    }

    public function cancel(PurchaseRequest $request, int $business, int $purchase): JsonResponse
    {
        try {
            return $this->respondSuccess($this->purchaseService->cancelPurchase($business, $purchase, $this->canSeeMoney($request, $business)), 'Purchase cancelled.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not cancel the purchase.');
        }
    }
}
