<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\StockRequest;
use App\Services\Client\StockService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Stock page: by warehouse, ledger, opening stock, adjustments, low-stock level (routes/client.php).
 */
final class StockController extends Controller
{
    public function __construct(private readonly StockService $stockService) {}

    public function index(StockRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->stockService->listStock($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Stock', meta: [
                'has_more' => $page['has_more'],
                'warehouses' => $page['warehouses'],
            ]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the stock.');
        }
    }

    public function movements(StockRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->stockService->listMovements($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Stock movements', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the stock movements.');
        }
    }

    public function opening(StockRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondCreated($this->stockService->addOpeningStock($business, $request->validated(), $this->canSeeMoney($request, $business)), 'Opening stock added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the opening stock.');
        }
    }

    public function adjust(StockRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondCreated($this->stockService->adjustStock($business, $request->validated(), $this->canSeeMoney($request, $business)), 'Stock adjusted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not adjust the stock.');
        }
    }

    public function setLowStockLevel(StockRequest $request, int $business, int $stock): JsonResponse
    {
        try {
            return $this->respondSuccess($this->stockService->setLowStockLevel($business, $stock, (float) $request->validated('low_stock_quantity')), 'Low-stock level saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the low-stock level.');
        }
    }
}
