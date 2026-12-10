<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ProductRequest;
use App\Services\Client\ProductService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Products and Product pages (routes/client.php).
 */
final class ProductController extends Controller
{
    public function __construct(private readonly ProductService $productService) {}

    public function index(ProductRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->productService->listProducts($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Products', meta: [
                'has_more' => $page['has_more'],
                'categories' => $page['categories'],
            ]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the products.');
        }
    }

    public function lookup(ProductRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->productService->lookupProduct($business, $request->validated('code'), $this->canSeeMoney($request, $business)), 'Product');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not find the product.');
        }
    }

    public function show(ProductRequest $request, int $business, int $product): JsonResponse
    {
        try {
            return $this->respondSuccess($this->productService->showProduct($business, $product, $this->canSeeMoney($request, $business)), 'Product');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the product.');
        }
    }

    public function store(ProductRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondCreated($this->productService->createProduct($business, $request->validated(), $this->canSeeMoney($request, $business)), 'Product added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the product.');
        }
    }

    public function update(ProductRequest $request, int $business, int $product): JsonResponse
    {
        try {
            return $this->respondSuccess($this->productService->updateProduct($business, $product, $request->validated(), $this->canSeeMoney($request, $business)), 'Product saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the product.');
        }
    }

    public function destroy(int $business, int $product): JsonResponse
    {
        try {
            $this->productService->deleteProduct($business, $product);

            return $this->respondSuccess(null, 'Product deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete the product.');
        }
    }

    public function generateBarcode(ProductRequest $request, int $business, int $product): JsonResponse
    {
        try {
            return $this->respondSuccess($this->productService->generateBarcode($business, $product, $this->canSeeMoney($request, $business)), 'Barcode generated.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not generate the barcode.');
        }
    }
}
