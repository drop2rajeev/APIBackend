<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ModuleLog;
use App\Models\Product;
use App\Models\Stock;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → products of a business: list, lookup by scan, add, edit, barcode, delete; cost and margin only for people who can see money.
 */
final class ProductService extends BaseService
{
    use PagedQueries;

    private const LIST_FIELDS = [
        'product_id', 'category_id', 'name', 'sku', 'barcode', 'hsn_code', 'unit', 'cost_price',
        'sale_price', 'mrp', 'tax_rate', 'total_stock_quantity', 'track_batch', 'is_active',
    ];

    public function __construct(
        private readonly CategoryService $categoryService,
        private readonly StockService $stockService,
    ) {}

    /** One page by name with the filters of the Products page, plus the categories for its filter box. */
    public function listProducts(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $keys = $this->keys($businessId);

        $query = $this->applyFilters(Product::query(), [
            ...$keys,
            ...array_filter(['category_id' => $filters['category_id'] ?? null]),
            ...match ($filters['status'] ?? null) {
                'active' => ['is_active' => true],
                'inactive' => ['is_active' => false],
                default => [],
            },
            ...match ($filters['stock'] ?? null) {
                'low' => ['product_id' => $this->applyFilters(Stock::query(), [...$keys, 'is_low_stock' => true])->select('product_id')],
                'out' => ['total_stock_quantity <=' => 0],
                default => [],
            },
            ...(($filters['barcode'] ?? null) === 'none' ? ['barcode' => null] : []),
        ]);
        $this->stockService->searchProducts($query, $filters['q'] ?? null);

        [$rows, $hasMore] = $this->numberedPage($query->orderBy('name')->orderBy('product_id')->select(self::LIST_FIELDS), (int) ($filters['page'] ?? 1));
        $categories = $this->categoryService->listCategories($businessId);
        $categoryNames = array_column($categories, 'name', 'category_id');

        return [
            'rows' => $rows->map(fn (Product $product): array => $this->formatProduct($product, $canSeeMoney, $categoryNames))->values()->all(),
            'has_more' => $hasMore,
            'categories' => $categories,
        ];
    }

    /** The product a scanner or a typed code names: exact SKU or barcode, live only. */
    public function lookupProduct(int $businessId, string $code, bool $canSeeMoney): array
    {
        $product = $this->applyFilters(Product::query(), [...$this->keys($businessId), 'barcode' => $code])->first(self::LIST_FIELDS)
            ?? $this->applyFilters(Product::query(), [...$this->keys($businessId), 'sku' => $code])->first(self::LIST_FIELDS)
            ?? throw new ApiException('No product has this code.', 404);

        return $this->formatProduct($product, $canSeeMoney);
    }

    /** One product with its category, its stock per warehouse and its live batches. */
    public function showProduct(int $businessId, int $productId, bool $canSeeMoney): array
    {
        $product = $this->findProduct($businessId, $productId);
        $categoryNames = array_column($this->categoryService->listCategories($businessId), 'name', 'category_id');

        return [
            ...$this->formatProduct($product, $canSeeMoney, $categoryNames),
            ...$this->stockService->productStock($product, $canSeeMoney),
        ];
    }

    public function createProduct(int $businessId, array $data, bool $canSeeMoney): array
    {
        $values = $this->checkedValues($businessId, $data);

        $product = DB::transaction(function () use ($businessId, $values, $data): Product {
            $product = Product::query()->create([...$this->keys($businessId), ...$values]);
            $this->stockService->createStockRows($product, (float) ($data['low_stock_quantity'] ?? 0));
            $this->log($product, 'created', $values);

            return $product;
        });

        return $this->showProduct($businessId, $product->product_id, $canSeeMoney);
    }

    public function updateProduct(int $businessId, int $productId, array $data, bool $canSeeMoney): array
    {
        $product = $this->findProduct($businessId, $productId);
        $values = $this->checkedValues($businessId, $data, $productId);

        $isBatchSwitch = $values['track_batch'] !== $product->track_batch;
        if ($isBatchSwitch && (float) $product->total_stock_quantity !== 0.0) {
            throw ValidationException::withMessages(['track_batch' => 'Batch tracking can change only while the product has no stock.']);
        }

        $product->update($values);

        $changes = ModuleLog::changesOf($product);
        if ($changes !== []) {
            $this->log($product, 'updated', $changes);
        }

        return $this->showProduct($businessId, $productId, $canSeeMoney);
    }

    /** Only with no stock left; the SKU and barcode are freed for a new product, and the category for deleting. */
    public function deleteProduct(int $businessId, int $productId): void
    {
        $product = $this->findProduct($businessId, $productId);

        if ((float) $product->total_stock_quantity !== 0.0) {
            throw new ApiException('This product still has stock. Adjust it to zero before deleting.', 409);
        }

        $freed = $product->only(['name', 'sku', 'barcode']);
        $product->fill(['sku' => null, 'barcode' => null, 'category_id' => null])->save();
        $product->delete();
        $this->log($product, 'deleted', $freed);
    }

    /** In-store EAN-13 for a product without one; a maker's code is never overwritten. */
    public function generateBarcode(int $businessId, int $productId, bool $canSeeMoney): array
    {
        $product = $this->findProduct($businessId, $productId);

        if ($product->barcode !== null) {
            throw new ApiException('This product already has a barcode.', 409);
        }

        $barcode = Product::storeBarcode($product->product_id);
        $this->assertCodeFree($businessId, 'barcode', $barcode, $productId);

        $product->update(['barcode' => $barcode]);
        $this->log($product, 'barcode_generated', ['barcode' => $barcode]);

        return $this->formatProduct($product, $canSeeMoney);
    }

    /** The validated fields with the category and the codes checked inside this business. */
    private function checkedValues(int $businessId, array $data, ?int $exceptProductId = null): array
    {
        if (! empty($data['category_id'])) {
            $this->categoryService->assertInBusiness($businessId, (int) $data['category_id']);
        }

        foreach (['sku', 'barcode'] as $field) {
            if (! empty($data[$field])) {
                $this->assertCodeFree($businessId, $field, $data[$field], $exceptProductId);
            }
        }

        return [
            'category_id' => $data['category_id'] ?? null,
            'name' => $data['name'],
            'sku' => $data['sku'] ?? null,
            'barcode' => $data['barcode'] ?? null,
            'hsn_code' => $data['hsn_code'] ?? null,
            'unit' => $data['unit'],
            'sale_price' => $data['sale_price'],
            'mrp' => $data['mrp'] ?? null,
            'tax_rate' => $data['tax_rate'],
            'track_batch' => (bool) ($data['track_batch'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    private function assertCodeFree(int $businessId, string $field, string $code, ?int $exceptProductId): void
    {
        $conditions = [...$this->keys($businessId), $field => $code];
        if ($exceptProductId !== null) {
            $conditions['product_id !='] = $exceptProductId;
        }

        if ($this->applyFilters(Product::query(), $conditions)->exists()) {
            $label = $field === 'sku' ? 'SKU' : 'barcode';
            throw ValidationException::withMessages([$field => "Another product already has this {$label}."]);
        }
    }

    /**
     * Money fields only for people who can see money; margin is on the price without GST (prices include GST).
     *
     * @param  array<int, string>  $categoryNames  category_id => name
     */
    private function formatProduct(Product $product, bool $canSeeMoney, array $categoryNames = []): array
    {
        $row = $product->only([
            'product_id', 'category_id', 'name', 'sku', 'barcode', 'hsn_code', 'unit',
            'sale_price', 'mrp', 'tax_rate', 'total_stock_quantity', 'track_batch', 'is_active',
        ]);
        $row['category_name'] = $categoryNames[$product->category_id] ?? null;

        if ($canSeeMoney) {
            $priceWithoutTax = (float) $product->sale_price / (1 + (float) $product->tax_rate / 100);
            $row['cost_price'] = $product->cost_price;
            $row['margin_percent'] = $priceWithoutTax > 0
                ? round(($priceWithoutTax - (float) $product->cost_price) / $priceWithoutTax * 100, 2)
                : null;
            $row['stock_value'] = round((float) $product->total_stock_quantity * (float) $product->cost_price, 2);
        }

        return $row;
    }

    /** A live product of this business; another business's id answers 404, exactly like a missing one. */
    private function findProduct(int $businessId, int $productId): Product
    {
        return $this->applyFilters(Product::query(), $this->keys($businessId))->findOrFail($productId);
    }

    private function log(Product $product, string $action, array $values): void
    {
        ModuleLog::record('products', $action, ['business_id' => $product->business_id, 'product_id' => $product->product_id], $values);
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
