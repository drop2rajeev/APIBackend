<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → stock of a business: per-warehouse quantities, the ledger, opening stock, adjustments; addMovement() is the one way any module changes stock.
 */
final class StockService extends BaseService
{
    use PagedQueries;

    /** Movements that bring stock in at a known cost and so move the product's weighted-average cost. */
    private const COSTED_IN_TYPES = ['opening', 'purchase', 'sale_return'];

    /** One stock row in every warehouse of the business for a new product, in one INSERT. */
    public function createStockRows(Product $product, float $lowStockQuantity = 0): void
    {
        $warehouseIds = $this->applyFilters(Warehouse::query(), ['business_id' => $product->business_id])->pluck('warehouse_id');

        $now = now();
        $authorId = $this->authUser->user_id;
        $rows = $warehouseIds->map(static fn (int $warehouseId): array => [
            'client_id' => $product->client_id,
            'business_id' => $product->business_id,
            'warehouse_id' => $warehouseId,
            'product_id' => $product->product_id,
            'quantity' => 0,
            'low_stock_quantity' => $lowStockQuantity,
            'created_at' => $now,
            'updated_at' => $now,
            'created_by' => $authorId,
            'updated_by' => $authorId,
        ]);

        Stock::query()->insert($rows->all());
    }

    /** Stock rows of the business with their product, by product name; low = at or under its warning level, out = nothing left. */
    public function listStock(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $query = Stock::query()
            ->join('products', 'products.product_id', '=', 'stocks.product_id')
            ->select([
                'stocks.stock_id', 'stocks.warehouse_id', 'stocks.product_id', 'stocks.quantity',
                'stocks.low_stock_quantity', 'stocks.is_low_stock',
                'products.name', 'products.sku', 'products.unit', 'products.cost_price', 'products.track_batch',
            ]);

        $query = $this->applyFilters($query, [
            'stocks.client_id' => $this->currentClientId(),
            'stocks.business_id' => $businessId,
            'products.deleted_at' => null,
            ...array_filter([
                'stocks.warehouse_id' => $filters['warehouse_id'] ?? null,
                'products.category_id' => $filters['category_id'] ?? null,
            ]),
            ...match ($filters['state'] ?? null) {
                'low' => ['stocks.is_low_stock' => true],
                'out' => ['stocks.quantity <=' => 0],
                default => [],
            },
        ]);
        $this->searchProducts($query, $filters['q'] ?? null, 'products.');

        [$rows, $hasMore] = $this->numberedPage($query->orderBy('products.name')->orderBy('stocks.stock_id'), (int) ($filters['page'] ?? 1));
        $warehouseNames = $this->warehouseNames($businessId);

        $formatRow = static function (Stock $stock) use ($canSeeMoney, $warehouseNames): array {
            $row = [
                ...$stock->only(['stock_id', 'warehouse_id', 'product_id', 'name', 'sku', 'unit', 'quantity', 'low_stock_quantity', 'is_low_stock']),
                'track_batch' => (bool) $stock->track_batch,
                'warehouse_name' => $warehouseNames[$stock->warehouse_id] ?? null,
            ];

            if ($canSeeMoney) {
                $row['cost_price'] = $stock->cost_price;
                $row['stock_value'] = round((float) $stock->quantity * (float) $stock->cost_price, 2);
            }

            return $row;
        };

        return [
            'rows' => $rows->map($formatRow)->values()->all(),
            'has_more' => $hasMore,
            'warehouses' => $warehouseNames->map(static fn (string $name, int $id): array => ['warehouse_id' => $id, 'name' => $name])->values()->all(),
        ];
    }

    /** The ledger newest first: one indexed query, plus one each for the products and people on the page. */
    public function listMovements(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $conditions = array_filter([
            'client_id' => $this->currentClientId(),
            'business_id' => $businessId,
            'product_id' => $filters['product_id'] ?? null,
            'warehouse_id' => $filters['warehouse_id'] ?? null,
            'movement_type' => $filters['movement_type'] ?? null,
            ...$this->dateRange($filters),
            'stock_movement_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        $query = $this->applyFilters(StockMovement::query()->with('user:user_id,name'), $conditions);
        [$rows, $nextBeforeId] = $this->cursorPage($query, 'stock_movement_id');

        $products = $this->applyFilters(Product::withTrashed(), ['product_id' => $rows->pluck('product_id')->unique()->values()])
            ->get(['product_id', 'name', 'sku', 'unit'])
            ->keyBy('product_id');
        $batchNumbers = $this->applyFilters(ProductBatch::query(), ['product_batch_id' => $rows->pluck('product_batch_id')->filter()->unique()->values()])
            ->pluck('batch_number', 'product_batch_id');
        $warehouseNames = $this->warehouseNames($businessId);

        $formatRow = static function (StockMovement $movement) use ($canSeeMoney, $products, $batchNumbers, $warehouseNames): array {
            $product = $products[$movement->product_id] ?? null;
            $row = [
                ...$movement->only(['stock_movement_id', 'product_id', 'warehouse_id', 'movement_type', 'quantity', 'balance_quantity', 'reference_type', 'reference_id', 'remarks']),
                'movement_label' => StockMovement::TYPES[$movement->movement_type],
                'product_name' => $product?->name,
                'sku' => $product?->sku,
                'unit' => $product?->unit,
                'batch_number' => $batchNumbers[$movement->product_batch_id] ?? null,
                'warehouse_name' => $warehouseNames[$movement->warehouse_id] ?? null,
                'user' => $movement->user?->only(['user_id', 'name']),
                'created_at' => $movement->created_at?->toIso8601String(),
            ];

            if ($canSeeMoney) {
                $row['unit_cost'] = $movement->unit_cost;
            }

            return $row;
        };

        return [
            'rows' => $rows->map($formatRow)->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** Stock per warehouse and the live batches of one product, for its page. */
    public function productStock(Product $product, bool $canSeeMoney): array
    {
        $keys = ['business_id' => $product->business_id, 'product_id' => $product->product_id];
        $warehouseNames = $this->warehouseNames($product->business_id);

        $stocks = $this->applyFilters(Stock::query(), $keys)
            ->orderBy('warehouse_id')
            ->get(['stock_id', 'warehouse_id', 'quantity', 'low_stock_quantity', 'is_low_stock'])
            ->map(static fn (Stock $stock): array => [...$stock->toArray(), 'warehouse_name' => $warehouseNames[$stock->warehouse_id] ?? null]);

        $batches = [];
        if ($product->track_batch) {
            $batchFields = ['product_batch_id', 'warehouse_id', 'batch_number', 'expiry_date', 'quantity', 'mrp', ...($canSeeMoney ? ['unit_cost'] : [])];

            $batches = $this->applyFilters(ProductBatch::query(), [...$keys, 'quantity >' => 0])
                ->orderBy('expiry_date')
                ->get($batchFields)
                ->map(static fn (ProductBatch $batch): array => [...$batch->toArray(), 'warehouse_name' => $warehouseNames[$batch->warehouse_id] ?? null])
                ->all();
        }

        return ['stocks' => $stocks->all(), 'batches' => $batches];
    }

    /** Opening stock is entered once per product and warehouse; later changes are adjustments or purchases. */
    public function addOpeningStock(int $businessId, array $data, bool $canSeeMoney): array
    {
        return DB::transaction(function () use ($businessId, $data, $canSeeMoney): array {
            $product = $this->lockProduct($businessId, (int) $data['product_id']);
            $this->findWarehouse($businessId, (int) $data['warehouse_id']);

            $hasMovement = $this->applyFilters(StockMovement::query(), [
                'business_id' => $businessId,
                'product_id' => $product->product_id,
                'warehouse_id' => $data['warehouse_id'],
            ])->exists();

            if ($hasMovement) {
                throw new ApiException('This product already has stock history in this warehouse; use an adjustment instead.', 409);
            }

            // Without money access the cost is not theirs to set: the product's current cost is used.
            $unitCost = $canSeeMoney ? (float) $data['unit_cost'] : (float) $product->cost_price;

            $movement = $this->addMovement($product, (int) $data['warehouse_id'], 'opening', (float) $data['quantity'], $unitCost, [
                'batch_number' => $data['batch_number'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'mrp' => $data['mrp'] ?? null,
                'remarks' => $data['remarks'] ?? null,
            ]);

            return $this->movementResult($movement, $canSeeMoney);
        });
    }

    /** A counted, damaged or expired difference; the unit cost is the batch's or the product's current one. */
    public function adjustStock(int $businessId, array $data, bool $canSeeMoney): array
    {
        return DB::transaction(function () use ($businessId, $data, $canSeeMoney): array {
            $product = $this->lockProduct($businessId, (int) $data['product_id']);
            $this->findWarehouse($businessId, (int) $data['warehouse_id']);

            $reason = StockMovement::ADJUSTMENT_REASONS[$data['reason']];
            $remarks = trim($reason.': '.($data['remarks'] ?? ''), ': ');

            $movement = $this->addMovement($product, (int) $data['warehouse_id'], 'adjustment', (float) $data['quantity'], null, [
                'product_batch_id' => $data['product_batch_id'] ?? null,
                'remarks' => $remarks,
            ]);

            return $this->movementResult($movement, $canSeeMoney);
        });
    }

    /** The warning level of one product in one warehouse; the database recalculates is_low_stock. */
    public function setLowStockLevel(int $businessId, int $stockId, float $lowStockQuantity): array
    {
        $stock = $this->applyFilters(Stock::query(), [
            'client_id' => $this->currentClientId(),
            'business_id' => $businessId,
        ])->findOrFail($stockId, ['stock_id', 'quantity', 'low_stock_quantity']);

        $stock->update(['low_stock_quantity' => $lowStockQuantity]);

        return $stock->refresh()->only(['stock_id', 'quantity', 'low_stock_quantity', 'is_low_stock']);
    }

    /**
     * Moves stock of a locked product in one warehouse and writes its ledger row; call inside DB::transaction after lockProduct().
     * An incoming batch is found or created by batch_number; any other batch movement names product_batch_id.
     *
     * @param  float|null  $unitCost  cost of an incoming costed unit; null = the batch's or the product's current cost
     * @param  array{batch_number?: ?string, expiry_date?: ?string, mrp?: mixed, product_batch_id?: ?int, remarks?: ?string, reference_type?: ?string, reference_id?: ?int}  $details
     */
    public function addMovement(Product $product, int $warehouseId, string $type, float $quantity, ?float $unitCost, array $details = []): StockMovement
    {
        $keys = ['business_id' => $product->business_id, 'product_id' => $product->product_id, 'warehouse_id' => $warehouseId];

        $stock = $this->applyFilters(Stock::query(), $keys)->lockForUpdate()->firstOrFail();
        $newQuantity = round((float) $stock->quantity + $quantity, 3);
        if ($newQuantity < 0) {
            throw ValidationException::withMessages(['quantity' => "Only {$this->quantityText($stock->quantity)} {$product->unit} in stock in this warehouse."]);
        }

        $batch = $product->track_batch ? $this->lockBatch($product, $warehouseId, $quantity, $unitCost, $details) : null;
        $unitCost ??= $batch ? (float) $batch->unit_cost : (float) $product->cost_price;

        if ($batch) {
            $batch->quantity = round((float) $batch->quantity + $quantity, 3);
            $batch->save();
        }

        $stock->update(['quantity' => $newQuantity]);

        // Weighted average over all stock on hand; stock at or below zero takes the new cost as it is.
        $oldTotal = (float) $product->total_stock_quantity;
        $newTotal = round($oldTotal + $quantity, 3);
        if (in_array($type, self::COSTED_IN_TYPES, true) && $quantity > 0) {
            $product->cost_price = $oldTotal > 0
                ? round(($oldTotal * (float) $product->cost_price + $quantity * $unitCost) / $newTotal, 2)
                : $unitCost;
        }
        $product->total_stock_quantity = $newTotal;
        $product->save();

        return StockMovement::query()->create([
            ...$keys,
            'client_id' => $product->client_id,
            'product_batch_id' => $batch?->product_batch_id,
            'movement_type' => $type,
            'quantity' => $quantity,
            'balance_quantity' => $newQuantity,
            'unit_cost' => $unitCost,
            'reference_type' => $details['reference_type'] ?? null,
            'reference_id' => $details['reference_id'] ?? null,
            'remarks' => $details['remarks'] ?? null,
        ]);
    }

    /** The business's active warehouses, the default first: the "from" / "into" choice of every document form. */
    public function activeWarehouses(int $businessId): array
    {
        return $this->applyFilters(Warehouse::query(), ['business_id' => $businessId, 'is_active' => true])
            ->orderByDesc('is_default')
            ->orderBy('warehouse_id')
            ->get(['warehouse_id', 'name'])
            ->toArray();
    }

    /** First expiry first: the batch of a locked product that holds the quantity and runs out soonest (no expiry last). */
    public function pickBatch(Product $product, int $warehouseId, float $quantity): int
    {
        $batchId = $this->applyFilters(ProductBatch::query(), [
            'business_id' => $product->business_id,
            'product_id' => $product->product_id,
            'warehouse_id' => $warehouseId,
            'quantity >=' => $quantity,
        ])->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')
            ->orderBy('product_batch_id')
            ->value('product_batch_id');

        return $batchId ?? throw ValidationException::withMessages(['quantity' => "No single batch of {$product->name} holds {$this->quantityText($quantity)} {$product->unit}: pick the batch or split the line."]);
    }

    /** The product row locked for this transaction: every stock change of one product runs one after another. */
    public function lockProduct(int $businessId, int $productId): Product
    {
        return $this->applyFilters(Product::query(), [
            'client_id' => $this->currentClientId(),
            'business_id' => $businessId,
        ])->lockForUpdate()->findOrFail($productId);
    }

    /** Stock search: name contains, or the exact SKU / barcode a scanner sends. */
    public function searchProducts(Builder $query, ?string $search, string $prefix = ''): void
    {
        $search = trim((string) $search);
        if ($search === '') {
            return;
        }

        // An OR group, so written by hand (module-architecture skill).
        $query->where(static function (Builder $group) use ($search, $prefix): void {
            $group->where("{$prefix}name", 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere("{$prefix}sku", $search)
                ->orWhere("{$prefix}barcode", $search);
        });
    }

    private function lockBatch(Product $product, int $warehouseId, float $quantity, ?float $unitCost, array $details): ProductBatch
    {
        $keys = ['business_id' => $product->business_id, 'product_id' => $product->product_id, 'warehouse_id' => $warehouseId];

        if (! empty($details['product_batch_id'])) {
            $batch = $this->applyFilters(ProductBatch::query(), [...$keys, 'product_batch_id' => $details['product_batch_id']])->lockForUpdate()->first();
            if (! $batch) {
                throw ValidationException::withMessages(['product_batch_id' => 'Pick a batch of this product in this warehouse.']);
            }
        } elseif ($quantity > 0 && ! empty($details['batch_number'])) {
            $batch = $this->applyFilters(ProductBatch::query(), [...$keys, 'batch_number' => $details['batch_number']])->lockForUpdate()->first()
                ?? new ProductBatch([...$keys, 'client_id' => $product->client_id, 'batch_number' => $details['batch_number'], 'quantity' => 0]);

            // Stock added to an existing batch keeps its cost averaged inside the batch too.
            $oldQuantity = (float) $batch->quantity;
            $cost = $unitCost ?? (float) $batch->unit_cost;
            $batch->unit_cost = $oldQuantity > 0 ? round(($oldQuantity * (float) $batch->unit_cost + $quantity * $cost) / ($oldQuantity + $quantity), 2) : $cost;
            $batch->expiry_date = $details['expiry_date'] ?? $batch->expiry_date;
            $batch->mrp = $details['mrp'] ?? $batch->mrp;
        } else {
            $field = $quantity > 0 ? 'batch_number' : 'product_batch_id';
            throw ValidationException::withMessages([$field => 'This product tracks batches: name the batch.']);
        }

        if ((float) $batch->quantity + $quantity < 0) {
            throw ValidationException::withMessages(['quantity' => "Only {$this->quantityText($batch->quantity)} {$product->unit} left in this batch."]);
        }

        return $batch;
    }

    private function movementResult(StockMovement $movement, bool $canSeeMoney): array
    {
        $fields = ['stock_movement_id', 'product_id', 'warehouse_id', 'product_batch_id', 'movement_type', 'quantity', 'balance_quantity', 'remarks'];

        return $movement->only($canSeeMoney ? [...$fields, 'unit_cost'] : $fields);
    }

    private function findWarehouse(int $businessId, int $warehouseId): void
    {
        $exists = $this->applyFilters(Warehouse::query(), ['business_id' => $businessId, 'warehouse_id' => $warehouseId])->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['warehouse_id' => 'Pick a warehouse of this business.']);
        }
    }

    /** warehouse_id => name of the business; a handful of rows. */
    private function warehouseNames(int $businessId): Collection
    {
        return $this->applyFilters(Warehouse::query(), ['business_id' => $businessId])
            ->orderBy('warehouse_id')
            ->pluck('name', 'warehouse_id');
    }

    private function quantityText(mixed $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 3, '.', ''), '0'), '.');
    }

    private function currentClientId(): int
    {
        return $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);
    }
}
