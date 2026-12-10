<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Commission;
use App\Models\ModuleLog;
use App\Models\Order;
use App\Models\Party;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → commissions: set by hand on an order (owner / partners), owed to the party once the order is fully paid, lowered by returns, cancelled with the order, paid out as money-out payments; money data only.
 */
final class CommissionService extends BaseService
{
    use PagedQueries;

    private const FIELDS = ['commission_id', 'party_id', 'order_id', 'commission_basis', 'base_amount', 'commission_rate', 'commission_amount', 'status', 'payment_id', 'created_at'];

    public function __construct(private readonly PaymentService $paymentService) {}

    /** Newest first, with the totals per status for the same filters in one grouped query. */
    public function listCommissions(int $businessId, array $filters): array
    {
        $conditions = array_filter([
            ...$this->keys($businessId),
            'party_id' => $filters['party_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        $totals = $this->applyFilters(Commission::query(), $conditions)
            ->selectRaw('status, SUM(commission_amount) AS total, COUNT(*) AS commissions')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(static fn (Commission $row): array => [$row->status => ['total' => round((float) $row->getAttribute('total'), 2), 'commissions' => (int) $row->getAttribute('commissions')]]);

        $pageConditions = array_filter([
            ...$conditions,
            'status' => $filters['status'] ?? null,
            'commission_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        [$rows, $nextBeforeId] = $this->cursorPage($this->applyFilters(Commission::query(), $pageConditions)->select(self::FIELDS), 'commission_id');

        $partyNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $rows->pluck('party_id')->unique()->values()])->pluck('name', 'party_id');
        $orderNumbers = $this->applyFilters(Order::query(), ['order_id' => $rows->pluck('order_id')->unique()->values()])->pluck('order_no', 'order_id');

        return [
            'rows' => $rows->map(static fn (Commission $commission): array => [
                ...$commission->only(self::FIELDS),
                'party_name' => $partyNames[$commission->party_id] ?? null,
                'order_no' => $orderNumbers[$commission->order_id] ?? null,
            ])->values()->all(),
            'totals' => $totals->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** The order's live commission (pending / payable / paid), or null; for the order page of a money viewer. */
    public function commissionOf(int $orderId): ?array
    {
        return $this->applyFilters(Commission::query(), ['order_id' => $orderId, 'status !=' => 'cancelled'])->first(self::FIELDS)?->toArray();
    }

    /**
     * Owner / partners set or change the commission of a confirmed sale: fixed rupees, or a percent of the amount or profit (both without GST).
     * A paid commission no longer changes; if the order is already fully paid, the party is owed it at once.
     */
    public function setCommission(int $businessId, int $orderId, array $data): array
    {
        DB::transaction(function () use ($businessId, $orderId, $data): void {
            $order = $this->lockSale($businessId, $orderId);

            $isParty = $this->applyFilters(Party::query(), [...$this->keys($businessId), 'party_id' => $data['party_id']])->exists();
            if (! $isParty) {
                throw ValidationException::withMessages(['party_id' => 'Pick a customer, vendor or referrer of this business.']);
            }

            $basis = $data['commission_basis'];
            $revenue = round((float) $order->subtotal - (float) $order->discount_amount, 2);
            $base = match ($basis) {
                'order_amount' => $revenue,
                'profit' => round($revenue - (float) $order->cost_total, 2),
                default => null,
            };
            $amount = $base === null ? round((float) $data['commission_amount'], 2) : round($base * (float) $data['commission_rate'] / 100, 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['commission_amount' => 'The commission works out to nothing: check the basis and the rate.']);
            }

            $commission = $this->applyFilters(Commission::query(), ['order_id' => $orderId])->lockForUpdate()->first();
            if ($commission?->status === 'paid') {
                throw new ApiException('This commission is already paid out.', 409);
            }
            $isChange = $commission !== null && $commission->status !== 'cancelled';
            $this->releaseOwed($commission);

            $values = [
                'party_id' => $data['party_id'],
                'commission_basis' => $basis,
                'base_amount' => $base,
                'commission_rate' => $base === null ? null : $data['commission_rate'],
                'commission_amount' => $amount,
                'status' => 'pending',
                'payment_id' => null,
            ];
            $commission
                ? $commission->update($values)
                : Commission::query()->create([...$this->keys($businessId), 'order_id' => $orderId, ...$values]);

            $order->update(['commission_total' => $amount]);
            $this->paymentService->syncCommission($order);
            $this->log($order, $isChange ? 'commission_changed' : 'commission_set', ['party_id' => $data['party_id'], 'basis' => $basis, 'amount' => $amount]);
        });

        return $this->commissionOf($orderId) ?? [];
    }

    /** Owner / partners take a commission off the order before it is paid out. */
    public function removeCommission(int $businessId, int $orderId): void
    {
        DB::transaction(function () use ($businessId, $orderId): void {
            $order = $this->lockSale($businessId, $orderId);
            $commission = $this->applyFilters(Commission::query(), ['order_id' => $orderId, 'status' => ['pending', 'payable']])->lockForUpdate()->first();
            if (! $commission) {
                throw new ApiException('There is no unpaid commission on this order.', 409);
            }

            $this->cancel($order, $commission);
            $this->log($order, 'commission_removed', ['amount' => $commission->commission_amount]);
        });
    }

    /** Inside the order-cancel transaction: an unpaid commission goes with the order. */
    public function cancelForOrder(Order $order): void
    {
        $commission = $this->applyFilters(Commission::query(), ['order_id' => $order->order_id, 'status' => ['pending', 'payable']])->lockForUpdate()->first();
        if ($commission) {
            $this->cancel($order, $commission);
        }
    }

    /**
     * Inside the return-receive transaction: an unpaid commission shrinks by the share of the sale that came back
     * (what was left before this return → what is left after); nothing left = cancelled.
     */
    public function reduceForReturn(Order $return): void
    {
        $commission = $this->applyFilters(Commission::query(), ['order_id' => $return->parent_order_id, 'status' => ['pending', 'payable']])->lockForUpdate()->first();
        if (! $commission) {
            return;
        }

        $sale = $this->applyFilters(Order::query(), ['order_id' => $return->parent_order_id])->lockForUpdate()->first();
        $returnedBefore = (float) $this->applyFilters(Order::query(), [
            'parent_order_id' => $sale->order_id,
            'return_status' => ['received', 'refunded'],
            'order_id !=' => $return->order_id,
        ])->sum('grand_total');
        $leftBefore = (float) $sale->grand_total - $returnedBefore;
        $leftAfter = $leftBefore - (float) $return->grand_total;

        if ($leftAfter <= 0 || $leftBefore <= 0) {
            $this->cancel($sale, $commission);

            return;
        }

        $amount = round((float) $commission->commission_amount * $leftAfter / $leftBefore, 2);
        $this->releaseOwed($commission);
        $commission->update(['commission_amount' => $amount, 'status' => 'pending']);
        $sale->update(['commission_total' => $amount]);
        $this->paymentService->syncCommission($sale);
    }

    /** Money viewers with Payments = Edit pay out payable commissions: one money-out payment each. */
    public function payCommissions(int $businessId, array $data): array
    {
        return DB::transaction(function () use ($businessId, $data): array {
            $commissions = $this->applyFilters(Commission::query(), [...$this->keys($businessId), 'commission_id' => $data['commission_ids']])
                ->orderBy('commission_id')
                ->lockForUpdate()
                ->get();

            $notPayable = $commissions->where('status', '!=', 'payable');
            if ($commissions->count() !== count(array_unique($data['commission_ids'])) || $notPayable->isNotEmpty()) {
                throw ValidationException::withMessages(['commission_ids' => 'Only payable commissions of this business can be paid: their order must be fully paid first.']);
            }

            $paid = [];
            foreach ($commissions as $commission) {
                $payment = $this->paymentService->payCommission($commission, $data);
                ModuleLog::record('orders', 'commission_paid', ['business_id' => $businessId, 'order_id' => $commission->order_id], [
                    'amount' => $commission->commission_amount,
                    'payment_id' => $payment->payment_id,
                ]);
                $paid[] = $commission->commission_id;
            }

            return ['paid_commission_ids' => $paid];
        });
    }

    /** A payable commission is taken back off what the business owes the party (before it is changed or cancelled). */
    private function releaseOwed(?Commission $commission): void
    {
        if ($commission?->status === 'payable') {
            $this->applyFilters(Party::query(), ['party_id' => $commission->party_id])->increment('balance_amount', (float) $commission->commission_amount);
        }
    }

    private function cancel(Order $order, Commission $commission): void
    {
        $this->releaseOwed($commission);
        $commission->update(['status' => 'cancelled']);
        $order->update(['commission_total' => 0]);
    }

    private function lockSale(int $businessId, int $orderId): Order
    {
        $order = $this->applyFilters(Order::query(), [...$this->keys($businessId), 'order_type' => 'sale'])->lockForUpdate()->findOrFail($orderId);
        if ($order->status !== 'confirmed') {
            throw new ApiException('A commission goes on a confirmed order.', 409);
        }

        return $order;
    }

    private function log(Order $order, string $action, array $values): void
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
