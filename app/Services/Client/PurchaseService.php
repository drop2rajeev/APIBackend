<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ModuleLog;
use App\Models\Party;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Warehouse;
use App\Services\BaseService;
use App\Traits\NumbersDocuments;
use App\Traits\PagedQueries;
use App\Traits\TakesSnapshots;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → purchases of a business: drafts (lines with or without rates), receive (number, snapshots, stock in at landed cost, supplier owed), cancel; rates and totals only for people who can see money.
 */
final class PurchaseService extends BaseService
{
    use NumbersDocuments, PagedQueries, TakesSnapshots;

    private const HEADER_FIELDS = [
        'purchase_id', 'supplier_party_id', 'warehouse_id', 'purchase_no', 'supplier_invoice_no', 'purchase_date',
        'status', 'remarks', 'party_info', ...Purchase::MONEY_FIELDS,
    ];

    public function __construct(
        private readonly PartyService $partyService,
        private readonly StockService $stockService,
    ) {}

    /** Newest first, one indexed query plus one each for the vendors and warehouses named on the page. */
    public function listPurchases(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $month = isset($filters['month']) ? Carbon::createFromFormat('Y-m-d', $filters['month'].'-01')->startOfDay() : null;

        $conditions = array_filter([
            ...$this->keys($businessId),
            'purchase_type' => 'purchase',
            'status' => $filters['status'] ?? null,
            'supplier_party_id' => $filters['vendor_id'] ?? null,
            'warehouse_id' => $filters['warehouse_id'] ?? null,
            'purchase_date >=' => $month,
            'purchase_date <' => $month?->copy()->addMonth(),
            'purchase_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        $query = $this->applyFilters(Purchase::query(), $conditions)->select(self::HEADER_FIELDS);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            // An OR group, so written by hand: our number or the supplier's bill number.
            $query->where(static function (Builder $group) use ($search): void {
                $group->where('purchase_no', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('supplier_invoice_no', 'like', '%'.addcslashes($search, '%_\\').'%');
            });
        }

        [$rows, $nextBeforeId] = $this->cursorPage($query, 'purchase_id');
        $vendorNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $rows->pluck('supplier_party_id')->unique()->values()])->pluck('name', 'party_id');
        $warehouseNames = $this->applyFilters(Warehouse::withTrashed(), ['business_id' => $businessId])->pluck('name', 'warehouse_id');

        $formatRow = function (Purchase $purchase) use ($canSeeMoney, $vendorNames, $warehouseNames): array {
            return [
                ...$this->formatHeader($purchase, $canSeeMoney),
                'vendor_name' => $purchase->party_info['name'] ?? $vendorNames[$purchase->supplier_party_id] ?? null,
                'warehouse_name' => $warehouseNames[$purchase->warehouse_id] ?? null,
            ];
        };

        return [
            'rows' => $rows->map($formatRow)->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** What the purchase form offers: the business's warehouses and the GST rates. */
    public function formOptions(int $businessId): array
    {
        return ['warehouses' => $this->stockService->activeWarehouses($businessId), 'tax_rates' => Product::TAX_RATES];
    }

    /** The purchase with its lines and the names they point to. */
    public function showPurchase(int $businessId, int $purchaseId, bool $canSeeMoney): array
    {
        $purchase = $this->findPurchase($businessId, $purchaseId);
        $items = $this->applyFilters(PurchaseItem::query(), ['purchase_id' => $purchaseId])->orderBy('purchase_item_id')->get();

        $products = $this->applyFilters(Product::withTrashed(), ['product_id' => $items->pluck('product_id')->unique()->values()])
            ->get(['product_id', 'name', 'sku', 'unit', 'track_batch'])
            ->keyBy('product_id');
        $vendorName = $this->applyFilters(Party::withTrashed(), ['party_id' => $purchase->supplier_party_id])->value('name');
        $warehouseName = $this->applyFilters(Warehouse::withTrashed(), ['warehouse_id' => $purchase->warehouse_id])->value('name');

        $lineFields = ['purchase_item_id', 'product_id', 'batch_number', 'expiry_date', 'quantity', 'tax_rate', ...($canSeeMoney ? PurchaseItem::MONEY_FIELDS : [])];

        return [
            ...$this->formatHeader($purchase, $canSeeMoney),
            'vendor_name' => $purchase->party_info['name'] ?? $vendorName,
            'warehouse_name' => $warehouseName,
            'items' => $items->map(static function (PurchaseItem $item) use ($lineFields, $products): array {
                $product = $products[$item->product_id] ?? null;

                return [
                    ...$item->only($lineFields),
                    'product_name' => $product?->name,
                    'sku' => $product?->sku,
                    'unit' => $product?->unit,
                    'track_batch' => (bool) $product?->track_batch,
                ];
            })->all(),
        ];
    }

    /** A draft: header + lines in one transaction; rates and charges only from people who can see money. */
    public function createDraft(int $businessId, array $data, bool $canSeeMoney, bool $canBackdate): array
    {
        $header = $this->checkedHeader($businessId, $data, $canSeeMoney, $canBackdate);
        $lines = $this->checkedLines($businessId, $data['items'], $canSeeMoney, []);

        $purchase = DB::transaction(function () use ($businessId, $header, $lines): Purchase {
            $purchase = Purchase::query()->create([...$this->keys($businessId), ...$header, ...$this->totals($lines, $header)]);
            $this->insertLines($purchase, $lines);
            $this->log($purchase, 'created', ['items' => count($lines)]);

            return $purchase;
        });

        return $this->showPurchase($businessId, $purchase->purchase_id, $canSeeMoney);
    }

    /** Only a draft changes; its lines are replaced. Without money access the earlier rates and charges stay. */
    public function updateDraft(int $businessId, int $purchaseId, array $data, bool $canSeeMoney, bool $canBackdate): array
    {
        $purchase = $this->findPurchase($businessId, $purchaseId);
        $this->assertDraft($purchase);

        $earlierRates = $this->applyFilters(PurchaseItem::query(), ['purchase_id' => $purchaseId])->pluck('unit_price', 'product_id')->all();
        $header = $this->checkedHeader($businessId, $data, $canSeeMoney, $canBackdate);
        if (! $canSeeMoney) {
            $header['discount_amount'] = $purchase->discount_amount;
            $header['other_charges_amount'] = $purchase->other_charges_amount;
        }
        $lines = $this->checkedLines($businessId, $data['items'], $canSeeMoney, $earlierRates);

        DB::transaction(function () use ($purchase, $header, $lines): void {
            $purchase->update([...$header, ...$this->totals($lines, $header)]);
            $this->applyFilters(PurchaseItem::query(), ['purchase_id' => $purchase->purchase_id])->delete();
            $this->insertLines($purchase, $lines);
            $this->log($purchase, 'updated', ['items' => count($lines)]);
        });

        return $this->showPurchase($businessId, $purchaseId, $canSeeMoney);
    }

    /**
     * Number, freeze the supplier and business, stock every line in at its landed cost and add the total to what the supplier is owed.
     * Needs money access: the rates decide the landed cost and the product's average cost.
     */
    public function receivePurchase(int $businessId, int $purchaseId, bool $canSeeMoney): array
    {
        if (! $canSeeMoney) {
            throw new ApiException('Someone who can see money (owner, partner, Accounts) checks the rates and receives this purchase.', 403);
        }

        DB::transaction(function () use ($businessId, $purchaseId): void {
            $purchase = $this->applyFilters(Purchase::query(), $this->keys($businessId))->lockForUpdate()->findOrFail($purchaseId);
            $this->assertDraft($purchase);

            $items = $this->applyFilters(PurchaseItem::query(), ['purchase_id' => $purchaseId])->orderBy('product_id')->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Add at least one product.']);
            }

            $number = $this->nextDocumentNumber(Purchase::class, $businessId, 'PUR', $purchase->purchase_date);
            $subtotal = (float) $purchase->subtotal;
            $spread = (float) $purchase->other_charges_amount - (float) $purchase->discount_amount;

            // Landed unit cost = (line value + its share of charges less discount) ÷ quantity; products in id order, so two receipts never deadlock.
            foreach ($items as $item) {
                $lineTotal = (float) $item->line_total;
                $share = $subtotal > 0 ? $spread * $lineTotal / $subtotal : 0;
                $landedCost = round(($lineTotal + $share) / (float) $item->quantity, 2);
                $item->update(['landed_cost' => $landedCost]);

                $product = $this->stockService->lockProduct($businessId, $item->product_id);
                $this->stockService->addMovement($product, $purchase->warehouse_id, 'purchase', (float) $item->quantity, $landedCost, [
                    'batch_number' => $item->batch_number,
                    'expiry_date' => $item->expiry_date?->toDateString(),
                    'reference_type' => 'purchase',
                    'reference_id' => $purchase->purchase_id,
                ]);
            }

            // − = the business owes the supplier.
            $this->applyFilters(Party::query(), ['party_id' => $purchase->supplier_party_id])->decrement('balance_amount', (float) $purchase->grand_total);

            $purchase->update([
                'purchase_no' => $number['number'],
                'financial_year' => $number['financial_year'],
                'sequence_no' => $number['sequence_no'],
                'status' => 'received',
                'party_info' => $this->partySnapshot($purchase->supplier_party_id),
                'business_info' => $this->businessSnapshot($businessId),
            ]);
            $this->log($purchase, 'received', ['purchase_no' => $number['number'], 'grand_total' => $purchase->grand_total]);
        });

        return $this->showPurchase($businessId, $purchaseId, true);
    }

    /** Only a draft is cancelled; a received purchase is undone by a purchase return. */
    public function cancelPurchase(int $businessId, int $purchaseId, bool $canSeeMoney): array
    {
        $purchase = $this->findPurchase($businessId, $purchaseId);
        $this->assertDraft($purchase);

        $purchase->update(['status' => 'cancelled']);
        $this->log($purchase, 'cancelled');

        return $this->showPurchase($businessId, $purchaseId, $canSeeMoney);
    }

    /** Vendor and warehouse of this business; the date is today unless the person may backdate (Approve on Purchases). */
    private function checkedHeader(int $businessId, array $data, bool $canSeeMoney, bool $canBackdate): array
    {
        $this->partyService->findParty('vendors', $businessId, (int) $data['supplier_party_id']);

        $isWarehouseHere = $this->applyFilters(Warehouse::query(), ['business_id' => $businessId, 'warehouse_id' => $data['warehouse_id']])->exists();
        if (! $isWarehouseHere) {
            throw ValidationException::withMessages(['warehouse_id' => 'Pick a warehouse of this business.']);
        }

        $today = now()->toDateString();
        $purchaseDate = $data['purchase_date'] ?? $today;
        if ($purchaseDate !== $today && ! $canBackdate) {
            throw ValidationException::withMessages(['purchase_date' => 'Only someone with Approve on Purchases can enter another date.']);
        }

        return [
            'supplier_party_id' => $data['supplier_party_id'],
            'warehouse_id' => $data['warehouse_id'],
            'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
            'purchase_date' => $purchaseDate,
            'remarks' => $data['remarks'] ?? null,
            'discount_amount' => $canSeeMoney ? (float) ($data['discount_amount'] ?? 0) : 0,
            'other_charges_amount' => $canSeeMoney ? (float) ($data['other_charges_amount'] ?? 0) : 0,
        ];
    }

    /**
     * Lines with live products of this business; GST defaults to the product's rate.
     *
     * @param  array<int, string>  $earlierRates  product_id => unit_price kept from the draft for people without money access
     */
    private function checkedLines(int $businessId, array $items, bool $canSeeMoney, array $earlierRates): array
    {
        $productIds = array_values(array_unique(array_map(static fn (array $item): int => (int) $item['product_id'], $items)));
        $products = $this->applyFilters(Product::query(), [...$this->keys($businessId), 'product_id' => $productIds])
            ->get(['product_id', 'tax_rate', 'track_batch'])
            ->keyBy('product_id');

        $lines = [];
        foreach ($items as $index => $item) {
            $product = $products[(int) $item['product_id']] ?? throw ValidationException::withMessages(["items.{$index}.product_id" => 'Pick a product of this business.']);

            if ($product->track_batch && empty($item['batch_number'])) {
                throw ValidationException::withMessages(["items.{$index}.batch_number" => 'This product tracks batches: enter the batch number.']);
            }

            $quantity = (float) $item['quantity'];
            $unitPrice = $canSeeMoney ? (float) ($item['unit_price'] ?? 0) : (float) ($earlierRates[$product->product_id] ?? 0);
            $taxRate = $canSeeMoney && isset($item['tax_rate']) ? (float) $item['tax_rate'] : (float) $product->tax_rate;
            $lineTotal = round($quantity * $unitPrice, 2);

            $lines[] = [
                'product_id' => $product->product_id,
                'batch_number' => $product->track_batch ? $item['batch_number'] : null,
                'expiry_date' => $product->track_batch ? ($item['expiry_date'] ?? null) : null,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'tax_rate' => $taxRate,
                'tax_amount' => round($lineTotal * $taxRate / 100, 2),
                'line_total' => $lineTotal,
            ];
        }

        return $lines;
    }

    /** @return array{subtotal: float, tax_total: float, grand_total: float} */
    private function totals(array $lines, array $header): array
    {
        $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
        $taxTotal = round(array_sum(array_column($lines, 'tax_amount')), 2);

        return [
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'grand_total' => round($subtotal - $header['discount_amount'] + $header['other_charges_amount'] + $taxTotal, 2),
        ];
    }

    /** Every line in one INSERT. */
    private function insertLines(Purchase $purchase, array $lines): void
    {
        $now = now();
        $authorId = $this->authUser->user_id;

        $rows = array_map(static fn (array $line): array => [
            ...$line,
            'purchase_id' => $purchase->purchase_id,
            'created_at' => $now,
            'updated_at' => $now,
            'created_by' => $authorId,
            'updated_by' => $authorId,
        ], $lines);

        PurchaseItem::query()->insert($rows);
    }

    private function formatHeader(Purchase $purchase, bool $canSeeMoney): array
    {
        $fields = ['purchase_id', 'supplier_party_id', 'warehouse_id', 'purchase_no', 'supplier_invoice_no', 'purchase_date', 'status', 'remarks'];

        return $purchase->only($canSeeMoney ? [...$fields, ...Purchase::MONEY_FIELDS] : $fields);
    }

    private function assertDraft(Purchase $purchase): void
    {
        if ($purchase->status !== 'draft') {
            throw new ApiException('Only a draft can change; this purchase is '.$purchase->status.'.', 409);
        }
    }

    private function findPurchase(int $businessId, int $purchaseId): Purchase
    {
        return $this->applyFilters(Purchase::query(), $this->keys($businessId))->findOrFail($purchaseId);
    }

    private function log(Purchase $purchase, string $action, array $values = []): void
    {
        ModuleLog::record('purchases', $action, ['business_id' => $purchase->business_id, 'purchase_id' => $purchase->purchase_id], $values);
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
