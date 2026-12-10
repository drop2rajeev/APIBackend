<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ModuleLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → sales returns: requested → approved → received (stock back at the sale cost, customer owed) → refunded (cash, bank, credit note or kept on account), or rejected. A return is an order row with order_type = return; its timeline rows go on the sale it returns.
 */
final class ReturnService extends BaseService
{
    use PagedQueries;

    public function __construct(
        private readonly OrderService $orderService,
        private readonly StockService $stockService,
        private readonly PaymentService $paymentService,
        private readonly CreditNoteService $creditNoteService,
        private readonly CommissionService $commissionService,
    ) {}

    /** Newest first, with the sale each one returns. */
    public function listReturns(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $conditions = array_filter([
            ...$this->keys($businessId),
            'order_type' => 'return',
            'return_status' => $filters['status'] ?? null,
            'refund_method' => $filters['method'] ?? null,
            'parent_order_id' => $filters['order_id'] ?? null,
            'order_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        $fields = ['order_id', 'parent_order_id', 'order_date', 'return_status', 'refund_method', 'return_reason', 'grand_total', 'party_info', 'created_by', ...($canSeeMoney ? ['cost_total'] : [])];
        $query = $this->applyFilters(Order::query()->with('user:user_id,name'), $conditions)->select($fields);

        [$rows, $nextBeforeId] = $this->cursorPage($query, 'order_id');
        $saleNumbers = $this->applyFilters(Order::query(), ['order_id' => $rows->pluck('parent_order_id')->unique()->values()])->pluck('order_no', 'order_id');

        $formatRow = static fn (Order $return): array => [
            ...$return->only(array_diff($fields, ['party_info', 'created_by'])),
            'sale_order_no' => $saleNumbers[$return->parent_order_id] ?? null,
            'customer_name' => $return->party_info['name'] ?? 'Walk-in',
            'user' => $return->user?->only(['user_id', 'name']),
        ];

        return [
            'rows' => $rows->map($formatRow)->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    public function showReturn(int $businessId, int $returnId, bool $canSeeMoney): array
    {
        $return = $this->findReturn($businessId, $returnId);
        $sale = $this->applyFilters(Order::query(), ['order_id' => $return->parent_order_id])->first(['order_no', 'paid_amount']);

        return [
            ...$this->orderService->showOrder($businessId, $returnId, $canSeeMoney),
            'sale_order_no' => $sale?->order_no,
            'sale_paid_amount' => $sale?->paid_amount,
        ];
    }

    /**
     * Anyone with Orders = Edit records a request: lines of a confirmed sale, never more than was sold less earlier returns.
     * Each line is priced from the sold line's net price, so the refund matches what was paid for it.
     */
    public function requestReturn(int $businessId, int $saleId, array $data, bool $canSeeMoney): array
    {
        $returnId = DB::transaction(function () use ($businessId, $saleId, $data): int {
            $sale = $this->applyFilters(Order::query(), [...$this->keys($businessId), 'order_type' => 'sale'])->lockForUpdate()->findOrFail($saleId);
            if ($sale->status !== 'confirmed') {
                throw new ApiException('Only a confirmed sale can be returned.', 409);
            }

            $soldLines = $this->applyFilters(OrderItem::query(), ['order_id' => $saleId])->get()->keyBy('order_item_id');
            $returned = $this->orderService->returnedQuantities($saleId);
            $lines = [];

            foreach ($data['items'] as $index => $item) {
                $sold = $soldLines[(int) $item['order_item_id']] ?? throw ValidationException::withMessages(["items.{$index}.order_item_id" => 'Pick a line of this order.']);
                $left = round((float) $sold->quantity - ($returned[$sold->order_item_id] ?? 0), 3);
                $quantity = (float) $item['quantity'];

                if ($quantity > $left) {
                    throw ValidationException::withMessages(["items.{$index}.quantity" => "Only {$left} {$sold->unit} of {$sold->product_name} can still come back."]);
                }

                $share = $quantity / (float) $sold->quantity;
                $lines[] = [
                    ...$sold->only(['product_id', 'product_batch_id', 'product_name', 'hsn_code', 'unit', 'unit_price', 'tax_rate', 'unit_cost']),
                    'quantity' => $quantity,
                    'discount_amount' => round((float) $sold->discount_amount * $share, 2),
                    'tax_amount' => round((float) $sold->tax_amount * $share, 2),
                    'line_total' => round((float) $sold->line_total * $share, 2),
                    'parent_order_item_id' => $sold->order_item_id,
                    'is_restocked' => (bool) ($item['is_restocked'] ?? true),
                ];
            }

            $subtotal = round(array_sum(array_map(static fn (array $line): float => $line['quantity'] * (float) $line['unit_price'], $lines)), 2);
            $discount = round(array_sum(array_column($lines, 'discount_amount')), 2);
            $taxTotal = round(array_sum(array_column($lines, 'tax_amount')), 2);

            $return = Order::query()->create([
                ...$sale->only(['client_id', 'business_id', 'customer_party_id', 'warehouse_id', 'party_info', 'business_info']),
                'order_type' => 'return',
                'parent_order_id' => $saleId,
                'order_date' => today()->toDateString(),
                'status' => 'draft',
                'return_status' => 'requested',
                'return_reason' => $data['return_reason'],
                'remarks' => $data['remarks'] ?? null,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax_total' => $taxTotal,
                'grand_total' => round(array_sum(array_column($lines, 'line_total')) + $taxTotal, 2),
                'cost_total' => round(array_sum(array_map(static fn (array $line): float => $line['quantity'] * (float) $line['unit_cost'], $lines)), 2),
            ]);
            $this->insertLines($return, $lines);
            $this->log($return, 'return_requested', ['return_id' => $return->order_id, 'grand_total' => $return->grand_total, 'reason' => $return->return_reason]);

            return $return->order_id;
        });

        return $this->showReturn($businessId, $returnId, $canSeeMoney);
    }

    /** Approve on Orders: requested → approved. */
    public function approveReturn(int $businessId, int $returnId, bool $canSeeMoney): array
    {
        return $this->move($businessId, $returnId, ['requested'], $canSeeMoney, function (Order $return): void {
            $return->update(['return_status' => 'approved']);
            $this->log($return, 'return_approved', ['return_id' => $return->order_id]);
        });
    }

    /** Approve on Orders: a request not yet received is turned down; nothing moved, so nothing goes back. */
    public function rejectReturn(int $businessId, int $returnId, ?string $remarks, bool $canSeeMoney): array
    {
        return $this->move($businessId, $returnId, ['requested', 'approved'], $canSeeMoney, function (Order $return) use ($remarks): void {
            $return->update(['return_status' => 'rejected', 'status' => 'cancelled', 'remarks' => $remarks ?? $return->remarks]);
            $this->log($return, 'return_rejected', ['return_id' => $return->order_id, 'remarks' => $remarks]);
        });
    }

    /** The goods are back: restocked lines go into the warehouse at the cost they left with, damaged ones are written off; the customer is owed the value. */
    public function receiveReturn(int $businessId, int $returnId, bool $canSeeMoney): array
    {
        return $this->move($businessId, $returnId, ['approved'], $canSeeMoney, function (Order $return): void {
            $lines = $this->applyFilters(OrderItem::query(), ['order_id' => $return->order_id, 'is_restocked' => true])->orderBy('product_id')->get();

            foreach ($lines as $line) {
                $product = $this->stockService->lockProduct($return->business_id, $line->product_id);
                $this->stockService->addMovement($product, $return->warehouse_id, 'sale_return', (float) $line->quantity, (float) $line->unit_cost, [
                    'product_batch_id' => $line->product_batch_id,
                    'reference_type' => 'order',
                    'reference_id' => $return->order_id,
                ]);
            }

            // − = the business owes the customer this value until it is refunded.
            if ($return->customer_party_id) {
                $this->applyFilters(Party::query(), ['party_id' => $return->customer_party_id])->decrement('balance_amount', (float) $return->grand_total);
            }

            $return->update(['return_status' => 'received', 'status' => 'confirmed']);
            $this->commissionService->reduceForReturn($return);
            $this->log($return, 'return_received', ['return_id' => $return->order_id]);
        });
    }

    /**
     * Settle a received return: cash / bank pays the value out (never more than was paid on the sale), credit note issues it as store credit,
     * account keeps it on the customer's balance. A walk-in can only be refunded in cash or by bank.
     */
    public function refundReturn(int $businessId, int $returnId, array $data, bool $canSeeMoney): array
    {
        return $this->move($businessId, $returnId, ['received'], $canSeeMoney, function (Order $return) use ($data): void {
            $method = $data['refund_method'];
            if (! $return->customer_party_id && ! in_array($method, ['cash', 'bank'], true)) {
                throw ValidationException::withMessages(['refund_method' => 'A walk-in is refunded in cash or by bank.']);
            }

            $values = ['return_id' => $return->order_id, 'refund_method' => $method, 'amount' => $return->grand_total];

            if (in_array($method, ['cash', 'bank'], true)) {
                $this->assertRefundCovered($return);
                $this->paymentService->recordBillPayments($return, 'paid', [[
                    'payment_method' => $method,
                    'amount' => (float) $return->grand_total,
                    'transaction_reference' => $data['transaction_reference'] ?? null,
                ]]);
            } elseif ($method === 'credit_note') {
                $values['credit_note_no'] = $this->creditNoteService->issueForReturn($return)->credit_note_no;
            }

            $return->update(['return_status' => 'refunded', 'refund_method' => $method]);
            $this->log($return, 'refunded', $values);
        });
    }

    /** Money paid out over all refunds of the sale never exceeds what was received on it. */
    private function assertRefundCovered(Order $return): void
    {
        $paidOnSale = (float) $this->applyFilters(Order::query(), ['order_id' => $return->parent_order_id])->lockForUpdate()->value('paid_amount');
        $refundedBefore = (float) $this->applyFilters(Order::query(), ['parent_order_id' => $return->parent_order_id, 'order_type' => 'return'])->sum('paid_amount');

        $room = round($paidOnSale - $refundedBefore, 2);
        if ((float) $return->grand_total > $room) {
            throw ValidationException::withMessages(['refund_method' => "Only {$room} was paid on the sale and not yet refunded: keep the rest on account or as a credit note."]);
        }
    }

    /** One step of the flow on the locked return, only from the allowed statuses. */
    private function move(int $businessId, int $returnId, array $fromStatuses, bool $canSeeMoney, callable $step): array
    {
        DB::transaction(function () use ($businessId, $returnId, $fromStatuses, $step): void {
            $return = $this->applyFilters(Order::query(), [...$this->keys($businessId), 'order_type' => 'return'])->lockForUpdate()->findOrFail($returnId);
            if (! in_array($return->return_status, $fromStatuses, true)) {
                throw new ApiException("This return is {$return->return_status}.", 409);
            }

            $step($return);
        });

        return $this->showReturn($businessId, $returnId, $canSeeMoney);
    }

    private function insertLines(Order $return, array $lines): void
    {
        $now = now();
        $authorId = $this->authUser->user_id;

        OrderItem::query()->insert(array_map(
            static fn (array $line): array => [...$line, 'order_id' => $return->order_id, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $authorId, 'updated_by' => $authorId],
            $lines,
        ));
    }

    private function findReturn(int $businessId, int $returnId): Order
    {
        return $this->applyFilters(Order::query(), [...$this->keys($businessId), 'order_type' => 'return'])->findOrFail($returnId);
    }

    /** Return rows go on the sale's timeline, so one order shows its whole story. */
    private function log(Order $return, string $action, array $values): void
    {
        ModuleLog::record('orders', $action, ['business_id' => $return->business_id, 'order_id' => $return->parent_order_id], $values);
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
