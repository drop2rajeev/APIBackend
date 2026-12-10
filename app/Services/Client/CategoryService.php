<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Product;
use App\Services\BaseService;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → product categories of one business: Products = view lists them, Products = edit adds, renames and deletes an empty one.
 */
final class CategoryService extends BaseService
{
    private const FIELDS = ['category_id', 'client_id', 'business_id', 'name'];

    /** Every category of the business by name; a shop has tens, so no paging. */
    public function listCategories(int $businessId): array
    {
        return $this->applyFilters(Category::query(), [
            'client_id' => $this->currentClientId(),
            'business_id' => $businessId,
        ])
            ->orderBy('name')
            ->get(['category_id', 'name'])
            ->toArray();
    }

    public function createCategory(int $businessId, array $data): array
    {
        $clientId = $this->currentClientId();
        $this->assertNameFree($businessId, $data['name']);

        Category::query()->create([
            'client_id' => $clientId,
            'business_id' => $businessId,
            'name' => $data['name'],
        ]);

        return $this->listCategories($businessId);
    }

    public function updateCategory(int $businessId, int $categoryId, array $data): array
    {
        $category = $this->findBusinessCategory($businessId, $categoryId);
        $this->assertNameFree($businessId, $data['name'], $categoryId);

        $category->update(['name' => $data['name']]);

        return $this->listCategories($businessId);
    }

    /** Only an empty category; a deleted product lets go of its category when it is deleted. */
    public function deleteCategory(int $businessId, int $categoryId): array
    {
        $category = $this->findBusinessCategory($businessId, $categoryId);

        // Read here, not through ProductService: that service reads categories through this one, so a call back would loop.
        $hasProducts = $this->applyFilters(Product::query(), ['business_id' => $businessId, 'category_id' => $categoryId])->exists();
        if ($hasProducts) {
            throw new ApiException('Move its products to another category first.', 409);
        }

        $category->delete();

        return $this->listCategories($businessId);
    }

    /** A category picked in a product form must belong to the same business. */
    public function assertInBusiness(int $businessId, int $categoryId): void
    {
        $exists = $this->applyFilters(Category::query(), [
            'client_id' => $this->currentClientId(),
            'business_id' => $businessId,
            'category_id' => $categoryId,
        ])->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['category_id' => 'Pick a category of this business.']);
        }
    }

    /** The workplace of this sign-in; the route's workplace middleware has already refused one without it. */
    private function currentClientId(): int
    {
        return $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);
    }

    /** A category of this business; another business's id answers 404, exactly like a missing one. */
    private function findBusinessCategory(int $businessId, int $categoryId): Category
    {
        return $this->applyFilters(Category::query(), [
            'client_id' => $this->currentClientId(),
            'business_id' => $businessId,
        ])->findOrFail($categoryId, self::FIELDS);
    }

    private function assertNameFree(int $businessId, string $name, ?int $exceptCategoryId = null): void
    {
        $conditions = ['business_id' => $businessId, 'name' => $name];
        if ($exceptCategoryId !== null) {
            $conditions['category_id !='] = $exceptCategoryId;
        }

        if ($this->applyFilters(Category::query(), $conditions)->exists()) {
            throw ValidationException::withMessages(['name' => 'A category with this name already exists.']);
        }
    }
}
