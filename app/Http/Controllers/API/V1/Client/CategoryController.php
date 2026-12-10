<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\CategoryRequest;
use App\Services\Client\CategoryService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Business page, Categories tab (routes/client.php).
 */
final class CategoryController extends Controller
{
    public function __construct(private readonly CategoryService $categoryService) {}

    public function index(int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->categoryService->listCategories($business), 'Categories');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the categories.');
        }
    }

    public function store(CategoryRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondCreated($this->categoryService->createCategory($business, $request->validated()), 'Category added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the category.');
        }
    }

    public function update(CategoryRequest $request, int $business, int $category): JsonResponse
    {
        try {
            return $this->respondSuccess($this->categoryService->updateCategory($business, $category, $request->validated()), 'Category saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the category.');
        }
    }

    public function destroy(int $business, int $category): JsonResponse
    {
        try {
            return $this->respondSuccess($this->categoryService->deleteCategory($business, $category), 'Category deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete the category.');
        }
    }
}
