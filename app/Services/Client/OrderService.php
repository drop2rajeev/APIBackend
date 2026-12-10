<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ModuleLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\PartyAddress;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\BaseService;
use App\Traits\NumbersDocuments;
use App\Traits\PagedQueries;
use App\Traits\TakesSnapshots;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → sales of a business: held bills (drafts, no stock reserved), confirm (number, snapshots, stock out at cost, customer owes, money taken at the counter), cancel; cost and margin only for people who can see money.
 */
final class OrderService extends BaseService
{
    use NumbersDocuments, PagedQueries, TakesSnapshots;

    private const HEADER_FIELDS = [
        'order_id', 'customer_party_id', 'warehouse_id', 'order_type', 'parent_order_id', 'return_status', 'refund_method', 'return_reason',
        'order_no', 'hold_label', 'order_date', 'status', 'payment_status',
        'delivery_method', 'subtotal', 'discount_amount', 'shipping_charge', 'tax_total', 'round_off_amount', 'grand_total',
        'paid_amount', 'remarks', 'party_info', 'created_by', 'created_at', ...Order::MONEY_FIELDS,
    ];

    public function __construct(
        private readonly StockService $stockService,
        private readonly PaymentService $paymentService,
        private readonly DocumentService $documentService,
        private readonly CommissionService $commissionService,
    ) {}

    /** Newest first; held bills are status=draft. One indexed query plus the people and live customer names of the page. */
    public function listOrders(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $conditions = array_filter([
            ...$this->keys($businessId),
            'order_type' => 'sale',
            'status' => $filters['status'] ?? null,
            'payment_status' => $filters['payment'] ?? null,
            'customer_party_id' => $filters['customer_id'] ?? null,
            ...$this->dateRange($filters, 'order_date'),
            'order_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        $query = $this->applyFilters(Order::query()->with('user:user_id,name'), $conditions)->select(self::HEADER_FIELDS);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            // An OR group, so written by hand: our number or the held bill's label.
            $query->where(static function (Builder $group) use ($search): void {
                $group->where('order_no', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('hold_label', 'like', '%'.addcslashes($search, '%_\\').'%');
            });
        }

        [$rows, $nextBeforeId] = $this->cursorPage($query, 'order_id');
        $customerNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $rows->pluck('customer_party_id')->filter()->unique()->values()])->pluck('name', 'party_id');

        $formatRow = fn (Order $order): array => [
            ...$this->formatHeader($order, $canSeeMoney),
            'customer_name' => $this->customerName($order, $customerNames->all()),
            'user' => $order->user?->only(['user_id', 'name']),
            'created_at' => $order->created_at?->toIso8601String(),
        ];

        return [
            'rows' => $rows->map($formatRow)->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** What the sale screen offers: warehouses and the payment methods a cashier types. */
    public function formOptions(int $businessId): array
    {
        $methods = array_intersect_key(Payment::METHODS, array_flip(Payment::TYPED_METHODS));

        return ['warehouses' => $this->stockService->activeWarehouses($businessId), 'payment_methods' => $methods];
    }

    /** The order with its lines; a draft's lines also carry the product's live stock and batch flag for the counter. */
    public function showOrder(int $businessId, int $orderId, bool $canSeeMoney): array
    {
        $order = $this->findOrder($businessId, $orderId);
        $items = $this->applyFilters(OrderItem::query(), ['order_id' => $orderId])->orderBy('order_item_id')->get();
        $products = $this->applyFilters(Product::withTrashed(), ['product_id' => $items->pluck('product_id')->unique()->values()])
            ->get(['product_id', 'sku', 'barcode', 'sale_price', 'track_batch', 'total_stock_quantity'])
            ->keyBy('product_id');
        $customerName = $order->customer_party_id ? $this->applyFilters(Party::withTrashed(), ['party_id' => $order->customer_party_id])->value('name') : null;
        $warehouseName = $this->applyFilters(Warehouse::withTrashed(), ['warehouse_id' => $order->warehouse_id])->value('name');

        $returned = $order->order_type === 'sale' && $order->status === 'confirmed' ? $this->returnedQuantities($orderId) : [];

        $lineFields = ['order_item_id', 'product_id', 'product_batch_id', 'parent_order_item_id', 'is_restocked', 'product_name', 'hsn_code', 'unit', 'quantity', 'unit_price', 'discount_amount', 'tax_rate', 'tax_amount', 'line_total', ...($canSeeMoney ? ['unit_cost'] : [])];

        return [
            ...$this->formatHeader($order, $canSeeMoney),
            'customer_name' => $this->customerName($order, [$order->customer_party_id => $customerName]),
            'warehouse_name' => $warehouseName,
            'party_info' => $order->party_info,
            'invoice' => $order->status === 'draft' || $order->order_type === 'return' ? null : $this->documentService->invoiceOf($businessId, $orderId),
            ...($canSeeMoney && $order->order_type === 'sale' ? ['commission' => $this->commissionService->commissionOf($orderId)] : []),
            'items' => $items->map(static function (OrderItem $item) use ($lineFields, $products, $returned): array {
                $product = $products[$item->product_id] ?? null;
                $quantity = (float) $item->quantity;

                return [
                    ...$item->only($lineFields),
                    // The price the counter typed back, GST included: taxable value + GST + discount, per unit.
                    'price_with_tax' => $quantity > 0 ? round(((float) $item->line_total + (float) $item->tax_amount + (float) $item->discount_amount * (1 + (float) $item->tax_rate / 100)) / $quantity, 2) : 0,
                    'line_discount_with_tax' => round((float) $item->discount_amount * (1 + (float) $item->tax_rate / 100), 2),
                    'sku' => $product?->sku,
                    'barcode' => $product?->barcode,
                    'track_batch' => (bool) $product?->track_batch,
                    'stock_quantity' => $product?->total_stock_quantity,
                    'returned_quantity' => $returned[$item->order_item_id] ?? 0.0,
                ];
            })->all(),
        ];
    }

    /**
     * A new bill: held as a draft, or confirmed at once when `confirm` is set (one request at the counter).
     * A retry with the same idempotency key returns the first order.
     *
     * @return array{order: array<string, mixed>, is_new: bool}
     */
    public function createOrder(int $businessId, array $data, bool $canSeeMoney, bool $canBackdate): array
    {
        $keys = $this->keys($businessId);

        if (! empty($data['idempotency_key'])) {
            $firstId = $this->applyFilters(Order::query(), [...$keys, 'idempotency_key' => $data['idempotency_key']])->value('order_id');
            if ($firstId) {
                return ['order' => $this->showOrder($businessId, $firstId, $canSeeMoney), 'is_new' => false];
            }
        }

        $header = $this->checkedHeader($businessId, $data, $canBackdate);
        $lines = $this->pricedLines($businessId, $data['items'], (float) ($data['discount_amount'] ?? 0));

        $orderId = DB::transaction(function () use ($keys, $header, $lines, $data): int {
            $order = Order::query()->create([
                ...$keys,
                ...$header,
                ...$this->totals($lines, $header['shipping_charge']),
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
            $this->insertLines($order, $lines);
            $this->log($order, 'held', ['hold_label' => $order->hold_label, 'items' => count($lines), 'grand_total' => $order->grand_total]);

            if (! empty($data['confirm'])) {
                $this->confirm($order, $data['payments'] ?? []);
            }

            return $order->order_id;
        });

        return ['order' => $this->showOrder($businessId, $orderId, $canSeeMoney), 'is_new' => true];
    }

    /** A held bill is changed (lines replaced) and, with `confirm`, confirmed in the same transaction. */
    public function updateOrder(int $businessId, int $orderId, array $data, bool $canSeeMoney, bool $canBackdate): array
    {
        $header = $this->checkedHeader($businessId, $data, $canBackdate);
        $lines = $this->pricedLines($businessId, $data['items'], (float) ($data['discount_amount'] ?? 0));

        DB::transaction(function () use ($businessId, $orderId, $header, $lines, $data): void {
            $order = $this->applyFilters(Order::query(), $this->keys($businessId))->lockForUpdate()->findOrFail($orderId);
            $this->assertDraft($order);

            $order->update([...$header, ...$this->totals($lines, $header['shipping_charge'])]);
            $this->applyFilters(OrderItem::query(), ['order_id' => $orderId])->delete();
            $this->insertLines($order, $lines);
            $this->log($order, 'updated', ['items' => count($lines), 'grand_total' => $order->grand_total]);

            if (! empty($data['confirm'])) {
                $this->confirm($order, $data['payments'] ?? []);
            }
        });

        return $this->showOrder($businessId, $orderId, $canSeeMoney);
    }

    /**
     * A held bill is discarded (Approve on Sales); a confirmed order with no money taken is cancelled (Approve on Orders):
     * its stock comes back at the cost it left with and the customer no longer owes it. The number stays used.
     */
    public function cancelOrder(int $businessId, int $orderId, bool $canDiscardDraft, bool $canCancelConfirmed, bool $canSeeMoney): array
    {
        DB::transaction(function () use ($businessId, $orderId, $canDiscardDraft, $canCancelConfirmed): void {
            $order = $this->applyFilters(Order::query(), $this->keys($businessId))->lockForUpdate()->findOrFail($orderId);

            if ($order->status === 'cancelled') {
                throw new ApiException('This order is already cancelled.', 409);
            }
            if ($order->status === 'draft' && ! $canDiscardDraft) {
                throw new ApiException('Discarding a held bill needs Approve on Sales.', 403);
            }

            if ($order->status === 'confirmed') {
                if (! $canCancelConfirmed) {
                    throw new ApiException('Cancelling a confirmed order needs Approve on Orders.', 403);
                }
                $hasReturns = $this->applyFilters(Order::query(), ['parent_order_id' => $order->order_id, 'status !=' => 'cancelled'])->exists();
                if ($hasReturns) {
                    throw new ApiException('This order has returns: settle them instead of cancelling.', 409);
                }
                if ((float) $order->paid_amount > 0) {
                    throw new ApiException('Money was taken on this order: reverse its payments first, or take it back as a return.', 409);
                }

                $this->restock($order);
                if ($order->customer_party_id) {
                    $this->applyFilters(Party::query(), ['party_id' => $order->customer_party_id])->decrement('balance_amount', (float) $order->grand_total);
                }
            }

            $order->update(['status' => 'cancelled']);
            $this->documentService->cancelInvoices($order);
            $this->commissionService->cancelForOrder($order);
            $this->log($order, 'cancelled', ['order_no' => $order->order_no]);
        });

        return $this->showOrder($businessId, $orderId, $canSeeMoney);
    }

    /**
     * Quantity already taken back per sold line, over the order's returns that are not rejected.
     *
     * @return array<int, float> order_item_id => quantity
     */
    public function returnedQuantities(int $orderId): array
    {
        $returnIds = $this->applyFilters(Order::query()->select('order_id'), ['parent_order_id' => $orderId, 'status !=' => 'cancelled']);

        return $this->applyFilters(OrderItem::query(), ['order_id' => $returnIds])
            ->selectRaw('parent_order_item_id, SUM(quantity) AS returned')
            ->groupBy('parent_order_item_id')
            ->pluck('returned', 'parent_order_item_id')
            ->map(static fn (mixed $quantity): float => (float) $quantity)
            ->all();
    }

    /**
     * Inside the caller's transaction, on a locked draft: stock out line by line (products in id order, so two counters never deadlock),
     * number, freeze the customer and business, add the bill to what the customer owes and record the money taken now.
     */
    private function confirm(Order $order, array $payments): void
    {
        $items = $this->applyFilters(OrderItem::query(), ['order_id' => $order->order_id])->orderBy('product_id')->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Add at least one product.']);
        }

        // A walk-in has no account to owe on: the whole bill is paid now.
        $paidNow = round(array_sum(array_map(static fn (array $payment): float => (float) $payment['amount'], $payments)), 2);
        if (! $order->customer_party_id && $paidNow !== round((float) $order->grand_total, 2)) {
            throw ValidationException::withMessages(['payments' => "A walk-in pays the whole bill ({$order->grand_total}) now; pick a customer to give credit."]);
        }

        $costTotal = 0.0;
        foreach ($items as $item) {
            $product = $this->stockService->lockProduct($order->business_id, $item->product_id);
            $quantity = (float) $item->quantity;
            $batchId = $product->track_batch ? ($item->product_batch_id ?? $this->stockService->pickBatch($product, $order->warehouse_id, $quantity)) : null;

            $movement = $this->stockService->addMovement($product, $order->warehouse_id, 'sale', -$quantity, null, [
                'product_batch_id' => $batchId,
                'reference_type' => 'order',
                'reference_id' => $order->order_id,
            ]);

            $item->update(['unit_cost' => $movement->unit_cost, 'product_batch_id' => $batchId]);
            $costTotal += (float) $movement->unit_cost * $quantity;
        }

        $number = $this->nextDocumentNumber(Order::class, $order->business_id, 'ORD', $order->order_date);
        $deliveryAddressId = $order->delivery_method === 'delivery' ? ($order->party_info['delivery_address_id'] ?? null) : null;

        $order->update([
            'order_no' => $number['number'],
            'financial_year' => $number['financial_year'],
            'sequence_no' => $number['sequence_no'],
            'status' => 'confirmed',
            'cost_total' => round($costTotal, 2),
            'party_info' => $order->customer_party_id ? $this->partySnapshot($order->customer_party_id, $deliveryAddressId) : null,
            'business_info' => $this->businessSnapshot($order->business_id),
        ]);

        // + = the customer owes the business; the money taken now lowers it again.
        if ($order->customer_party_id) {
            $this->applyFilters(Party::query(), ['party_id' => $order->customer_party_id])->increment('balance_amount', (float) $order->grand_total);
        }
        $this->paymentService->recordBillPayments($order, 'received', $payments);
        $this->documentService->issueTaxInvoice($order);

        $this->log($order, 'confirmed', ['order_no' => $number['number'], 'grand_total' => $order->grand_total, 'paid_now' => $paidNow]);
    }

    /** Every line back into the warehouse it left, at the cost it left with. */
    private function restock(Order $order): void
    {
        $items = $this->applyFilters(OrderItem::query(), ['order_id' => $order->order_id])->orderBy('product_id')->get();

        foreach ($items as $item) {
            $product = $this->stockService->lockProduct($order->business_id, $item->product_id);
            $this->stockService->addMovement($product, $order->warehouse_id, 'sale_return', (float) $item->quantity, (float) $item->unit_cost, [
                'product_batch_id' => $item->product_batch_id,
                'reference_type' => 'order',
                'reference_id' => $order->order_id,
                'remarks' => 'Order cancelled',
            ]);
        }
    }

    /** Customer, warehouse and delivery of this business; the date is today unless the person may backdate (Approve on Sales). */
    private function checkedHeader(int $businessId, array $data, bool $canBackdate): array
    {
        $keys = $this->keys($businessId);
        $customerId = $data['customer_party_id'] ?? null;

        if ($customerId) {
            $isCustomer = $this->applyFilters(Party::query(), [...$keys, 'party_id' => $customerId, 'is_customer' => true])->exists();
            if (! $isCustomer) {
                throw ValidationException::withMessages(['customer_party_id' => 'Pick a customer of this business.']);
            }
        }

        $isWarehouseHere = $this->applyFilters(Warehouse::query(), ['business_id' => $businessId, 'warehouse_id' => $data['warehouse_id'], 'is_active' => true])->exists();
        if (! $isWarehouseHere) {
            throw ValidationException::withMessages(['warehouse_id' => 'Pick a warehouse of this business.']);
        }

        $isDelivery = ($data['delivery_method'] ?? 'pickup') === 'delivery';
        if ($isDelivery) {
            $hasAddress = $customerId && $this->applyFilters(PartyAddress::query(), ['party_id' => $customerId, 'party_address_id' => $data['delivery_address_id'] ?? 0])->exists();
            if (! $hasAddress) {
                throw ValidationException::withMessages(['delivery_address_id' => 'Delivery needs a customer and one of their addresses.']);
            }
        }

        $today = now()->toDateString();
        $orderDate = $data['order_date'] ?? $today;
        if ($orderDate !== $today && ! $canBackdate) {
            throw ValidationException::withMessages(['order_date' => 'Only someone with Approve on Sales can enter another date.']);
        }

        return [
            'customer_party_id' => $customerId,
            'warehouse_id' => $data['warehouse_id'],
            'hold_label' => $data['hold_label'] ?? null,
            'order_date' => $orderDate,
            'delivery_method' => $isDelivery ? 'delivery' : 'pickup',
            'shipping_charge' => $isDelivery ? round((float) ($data['shipping_charge'] ?? 0), 2) : 0.0,
            'remarks' => $data['remarks'] ?? null,
            // A held bill keeps only the chosen address id here; confirm replaces it with the full snapshot.
            'party_info' => $isDelivery ? ['delivery_address_id' => (int) $data['delivery_address_id']] : null,
        ];
    }

    /**
     * Lines from GST-inclusive counter prices: the bill discount is spread over the lines by value (the last line takes the rounding),
     * then each line's taxable value and GST are worked out from what the customer pays for it.
     */
    private function pricedLines(int $businessId, array $items, float $billDiscount): array
    {
        $productIds = array_values(array_unique(array_map(static fn (array $item): int => (int) $item['product_id'], $items)));
        $products = $this->applyFilters(Product::query(), [...$this->keys($businessId), 'product_id' => $productIds, 'is_active' => true])
            ->get(['product_id', 'name', 'hsn_code', 'unit', 'sale_price', 'tax_rate', 'track_batch'])
            ->keyBy('product_id');

        $draft = [];
        foreach ($items as $index => $item) {
            $product = $products[(int) $item['product_id']] ?? throw ValidationException::withMessages(["items.{$index}.product_id" => 'Pick an active product of this business.']);
            $price = isset($item['unit_price']) ? (float) $item['unit_price'] : (float) $product->sale_price;
            $gross = round((float) $item['quantity'] * $price, 2);
            $lineDiscount = round((float) ($item['discount_amount'] ?? 0), 2);

            if ($lineDiscount > $gross) {
                throw ValidationException::withMessages(["items.{$index}.discount_amount" => 'A discount cannot be more than the line.']);
            }

            $draft[] = ['product' => $product, 'item' => $item, 'price' => $price, 'gross' => $gross, 'net' => $gross - $lineDiscount];
        }

        $netTotal = array_sum(array_column($draft, 'net'));
        if ($billDiscount > $netTotal) {
            throw ValidationException::withMessages(['discount_amount' => 'The bill discount cannot be more than the bill.']);
        }

        $lines = [];
        $spreadLeft = round($billDiscount, 2);
        foreach ($draft as $position => $line) {
            $share = $position === array_key_last($draft) ? $spreadLeft : ($netTotal > 0 ? round($billDiscount * $line['net'] / $netTotal, 2) : 0.0);
            $spreadLeft = round($spreadLeft - $share, 2);

            $product = $line['product'];
            $taxRate = (float) $product->tax_rate;
            $exTax = static fn (float $amount): float => round($amount * 100 / (100 + $taxRate), 2);
            $paid = round($line['net'] - $share, 2);
            $lineTotal = $exTax($paid);
            $grossExTax = $exTax($line['gross']);

            $lines[] = [
                'product_id' => $product->product_id,
                'product_batch_id' => $product->track_batch ? ($line['item']['product_batch_id'] ?? null) : null,
                'product_name' => $product->name,
                'hsn_code' => $product->hsn_code,
                'unit' => $product->unit,
                'quantity' => (float) $line['item']['quantity'],
                'unit_price' => $exTax($line['price']),
                'discount_amount' => round($grossExTax - $lineTotal, 2),
                'tax_rate' => $taxRate,
                'tax_amount' => round($paid - $lineTotal, 2),
                'line_total' => $lineTotal,
                'gross_ex_tax' => $grossExTax,
            ];
        }

        return $lines;
    }

    /** Header totals; GST on delivery is charged at the rate of the biggest line, and the bill is rounded to the rupee. */
    private function totals(array $lines, float $shippingCharge): array
    {
        $subtotal = round(array_sum(array_column($lines, 'gross_ex_tax')), 2);
        $discount = round(array_sum(array_column($lines, 'discount_amount')), 2);
        $mainRate = $lines ? (float) collect($lines)->sortByDesc('line_total')->first()['tax_rate'] : 0.0;
        $taxTotal = round(array_sum(array_column($lines, 'tax_amount')) + $shippingCharge * $mainRate / 100, 2);

        $exact = round($subtotal - $discount + $shippingCharge + $taxTotal, 2);
        $grandTotal = round($exact);

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_total' => $taxTotal,
            'round_off_amount' => round($grandTotal - $exact, 2),
            'grand_total' => $grandTotal,
        ];
    }

    /** Every line in one INSERT. */
    private function insertLines(Order $order, array $lines): void
    {
        $now = now();
        $authorId = $this->authUser->user_id;

        $rows = array_map(static function (array $line) use ($order, $now, $authorId): array {
            unset($line['gross_ex_tax']);

            return [...$line, 'order_id' => $order->order_id, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $authorId, 'updated_by' => $authorId];
        }, $lines);

        OrderItem::query()->insert($rows);
    }

    /** The name as at order time once confirmed; the live name on a held bill; Walk-in without a customer. */
    private function customerName(Order $order, array $liveNames): string
    {
        return $order->party_info['name'] ?? ($order->customer_party_id ? ($liveNames[$order->customer_party_id] ?? '') : 'Walk-in');
    }

    /** Margin = revenue without GST − cost, only on confirmed orders and only for people who can see money. */
    private function formatHeader(Order $order, bool $canSeeMoney): array
    {
        $fields = array_diff(self::HEADER_FIELDS, ['party_info', 'created_by', 'created_at', ...Order::MONEY_FIELDS]);
        $header = $order->only($fields);

        if ($canSeeMoney) {
            $header += $order->only(Order::MONEY_FIELDS);
            $header['margin'] = $order->status === 'confirmed' ? round((float) $order->subtotal - (float) $order->discount_amount - (float) $order->cost_total, 2) : null;
        }

        return $header;
    }

    private function assertDraft(Order $order): void
    {
        if ($order->status !== 'draft') {
            throw new ApiException('Only a held bill can change; this order is '.$order->status.'.', 409);
        }
    }

    private function findOrder(int $businessId, int $orderId): Order
    {
        return $this->applyFilters(Order::query(), $this->keys($businessId))->findOrFail($orderId);
    }

    private function log(Order $order, string $action, array $values = []): void
    {
        ModuleLog::record('orders', $action, ['business_id' => $order->business_id, 'order_id' => $order->order_id], $values);
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
