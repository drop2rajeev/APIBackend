<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Commission;
use App\Models\CreditNote;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\Purchase;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → payments of a business: money in from customers, money out to vendors, against an order / purchase or on account; insert-only with reversals; money out only for people who can see money.
 */
final class PaymentService extends BaseService
{
    use PagedQueries;

    private const FIELDS = [
        'payment_id', 'party_id', 'payment_direction', 'reference_type', 'reference_id', 'amount', 'payment_method',
        'transaction_reference', 'reversed_payment_id', 'payment_date', 'remarks', 'created_by', 'created_at',
    ];

    /** Newest first; without money access only money in is listed. */
    public function listPayments(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $direction = $canSeeMoney ? ($filters['direction'] ?? null) : 'received';

        $conditions = array_filter([
            ...$this->keys($businessId),
            'payment_direction' => $direction,
            'payment_method' => $filters['method'] ?? null,
            'party_id' => $filters['party_id'] ?? null,
            ...(isset($filters['purchase_id']) ? ['reference_type' => 'purchase', 'reference_id' => $filters['purchase_id']] : []),
            ...(isset($filters['order_id']) ? ['reference_type' => 'order', 'reference_id' => $filters['order_id']] : []),
            ...$this->dateRange($filters, 'payment_date'),
            'payment_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        $query = $this->applyFilters(Payment::query()->with('user:user_id,name'), $conditions)->select(self::FIELDS);
        [$rows, $nextBeforeId] = $this->cursorPage($query, 'payment_id');

        $partyNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $rows->pluck('party_id')->filter()->unique()->values()])->pluck('name', 'party_id');
        $purchaseIds = $rows->where('reference_type', 'purchase')->pluck('reference_id')->unique()->values();
        // Bill numbers only when the page holds such bills: an on-account page costs no extra query.
        $purchaseNumbers = $purchaseIds->isEmpty() ? collect() : $this->applyFilters(Purchase::query(), ['purchase_id' => $purchaseIds])->pluck('purchase_no', 'purchase_id');
        $orderIds = $rows->where('reference_type', 'order')->pluck('reference_id')->unique()->values();
        $orderNumbers = $orderIds->isEmpty() ? collect() : $this->applyFilters(Order::query(), ['order_id' => $orderIds])->pluck('order_no', 'order_id');

        $formatRow = static function (Payment $payment) use ($partyNames, $purchaseNumbers, $orderNumbers): array {
            return [
                ...$payment->only(['payment_id', 'party_id', 'payment_direction', 'reference_type', 'reference_id', 'amount', 'payment_method', 'transaction_reference', 'reversed_payment_id', 'payment_date', 'remarks']),
                'method_label' => Payment::METHODS[$payment->payment_method] ?? $payment->payment_method,
                'party_name' => $partyNames[$payment->party_id] ?? null,
                'reference_label' => match ($payment->reference_type) {
                    'purchase' => $purchaseNumbers[$payment->reference_id] ?? null,
                    'order' => $orderNumbers[$payment->reference_id] ?? null,
                    'commission' => 'Commission',
                    null => 'On account',
                    default => null,
                },
                'user' => $payment->user?->only(['user_id', 'name']),
            ];
        };

        return [
            'rows' => $rows->map($formatRow)->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** Totals per direction and method in the period, in one grouped query. */
    public function summarize(int $businessId, array $filters, bool $canSeeMoney): array
    {
        $conditions = array_filter([
            ...$this->keys($businessId),
            'payment_direction' => $canSeeMoney ? null : 'received',
            ...$this->dateRange($filters, 'payment_date'),
        ], static fn (mixed $value): bool => $value !== null);

        $groups = $this->applyFilters(Payment::query(), $conditions)
            ->selectRaw('payment_direction, payment_method, SUM(amount) AS total, COUNT(*) AS payments')
            ->groupBy('payment_direction', 'payment_method')
            ->get();

        $totals = ['received' => 0.0, 'paid' => 0.0];
        $byMethod = [];
        foreach ($groups as $group) {
            $totals[$group->payment_direction] += (float) $group->total;
            $byMethod[] = [
                'direction' => $group->payment_direction,
                'method' => $group->payment_method,
                'method_label' => Payment::METHODS[$group->payment_method] ?? $group->payment_method,
                'total' => round((float) $group->total, 2),
                'payments' => (int) $group->payments,
            ];
        }

        $summary = ['received' => round($totals['received'], 2), 'by_method' => $byMethod];
        if ($canSeeMoney) {
            $summary['paid'] = round($totals['paid'], 2);
            $summary['net'] = round($totals['received'] - $totals['paid'], 2);
        }

        return $summary;
    }

    /**
     * One payment against a bill or on account; a retry with the same idempotency key returns the first one.
     * Money out needs money access; the bill row is locked so two payments never pay it twice.
     *
     * @return array{payment: array<string, mixed>, is_new: bool}
     */
    public function recordPayment(int $businessId, array $data, bool $canSeeMoney, bool $canBackdate): array
    {
        $keys = $this->keys($businessId);

        if (! empty($data['idempotency_key'])) {
            $first = $this->applyFilters(Payment::query(), [...$keys, 'idempotency_key' => $data['idempotency_key']])->first();
            if ($first) {
                return ['payment' => $this->formatPayment($first), 'is_new' => false];
            }
        }

        if ($data['payment_direction'] === 'paid' && ! $canSeeMoney) {
            throw new ApiException('Only someone who can see money records money paid out.', 403);
        }

        $paymentDate = $data['payment_date'] ?? now()->toDateString();
        if ($paymentDate !== now()->toDateString() && ! $canBackdate) {
            throw ValidationException::withMessages(['payment_date' => 'Only someone with Approve on Payments can enter another date.']);
        }

        $payment = DB::transaction(function () use ($keys, $data, $paymentDate): Payment {
            $partyId = isset($data['party_id']) ? (int) $data['party_id'] : null;
            $bill = null;

            if (! empty($data['reference_type'])) {
                $bill = $this->lockBill($keys, $data['reference_type'], (int) $data['reference_id']);
                $this->assertFitsBill($bill, $data['payment_direction'], (float) $data['amount']);
                $partyId = $bill instanceof Purchase ? $bill->supplier_party_id : $bill->customer_party_id;
            } elseif (! $partyId || ! $this->applyFilters(Party::query(), [...$keys, 'party_id' => $partyId])->exists()) {
                throw ValidationException::withMessages(['party_id' => 'Pick a customer or vendor of this business.']);
            }

            $payment = Payment::query()->create([
                ...$keys,
                'party_id' => $partyId,
                'payment_direction' => $data['payment_direction'],
                'reference_type' => $bill ? $data['reference_type'] : null,
                'reference_id' => $bill?->getKey(),
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'transaction_reference' => $data['transaction_reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'payment_date' => $paymentDate,
                'remarks' => $data['remarks'] ?? null,
            ]);

            $this->settle($payment, $bill);

            return $payment;
        });

        return ['payment' => $this->formatPayment($payment), 'is_new' => true];
    }

    /**
     * Payments on an order inside the caller's transaction (the order row is already locked): money taken for a sale,
     * or a refund paid out for a return. A credit note spent as payment is locked and used up by the amount.
     *
     * @param  list<array{payment_method: string, amount: float|string, transaction_reference?: ?string, credit_note_id?: ?int}>  $payments
     */
    public function recordBillPayments(Order $order, string $direction, array $payments): void
    {
        foreach ($payments as $index => $row) {
            $amount = (float) $row['amount'];
            $this->assertFitsBill($order, $direction, $amount, "payments.{$index}.amount");
            $creditNoteId = $row['payment_method'] === 'credit_note' ? $this->spendCreditNote($order, (int) ($row['credit_note_id'] ?? 0), $amount, $index) : null;

            $payment = Payment::query()->create([
                'client_id' => $order->client_id,
                'business_id' => $order->business_id,
                'party_id' => $order->customer_party_id,
                'payment_direction' => $direction,
                'reference_type' => 'order',
                'reference_id' => $order->order_id,
                'amount' => $amount,
                'payment_method' => $row['payment_method'],
                'credit_note_id' => $creditNoteId,
                'transaction_reference' => $row['transaction_reference'] ?? null,
                'payment_date' => now()->toDateString(),
            ]);
            $this->settle($payment, $order);
        }
    }

    /** A mistake is undone by an opposite row; the original stays, and neither can be reversed again. */
    public function reversePayment(int $businessId, int $paymentId, ?string $remarks, bool $canSeeMoney): array
    {
        $keys = $this->keys($businessId);

        $reversal = DB::transaction(function () use ($keys, $paymentId, $remarks, $canSeeMoney): Payment {
            $original = $this->applyFilters(Payment::query(), $keys)->lockForUpdate()->findOrFail($paymentId);

            if ($original->payment_direction === 'paid' && ! $canSeeMoney) {
                throw new ApiException('Only someone who can see money reverses money paid out.', 403);
            }
            if ($original->reversed_payment_id !== null) {
                throw new ApiException('This row is itself a reversal.', 409);
            }

            $isReversed = $this->applyFilters(Payment::query(), [...$keys, 'reversed_payment_id' => $paymentId])->exists();
            if ($isReversed) {
                throw new ApiException('This payment is already reversed.', 409);
            }

            $bill = in_array($original->reference_type, ['purchase', 'order'], true) ? $this->lockBill($keys, $original->reference_type, $original->reference_id, false) : null;

            $reversal = Payment::query()->create([
                ...$keys,
                ...$original->only(['party_id', 'reference_type', 'reference_id', 'amount', 'payment_method', 'credit_note_id', 'transaction_reference']),
                'payment_direction' => $original->payment_direction === 'paid' ? 'received' : 'paid',
                'reversed_payment_id' => $original->payment_id,
                'payment_date' => now()->toDateString(),
                'remarks' => $remarks ?? 'Reversal',
            ]);

            $this->settle($reversal, $bill);

            // A reversed payout makes the commission owed again.
            if ($original->reference_type === 'commission') {
                $this->applyFilters(Commission::query(), ['commission_id' => $original->reference_id])->update(['status' => 'payable', 'payment_id' => null]);
            }

            // Credit spent from a note goes back on it.
            if ($original->credit_note_id) {
                $note = $this->applyFilters(CreditNote::query(), ['credit_note_id' => $original->credit_note_id])->lockForUpdate()->first();
                $note->update(['used_amount' => round((float) $note->used_amount - (float) $original->amount, 2), 'status' => 'open']);
            }

            return $reversal;
        });

        return $this->formatPayment($reversal);
    }

    /** The party's running balance moves by the payment; a bill's paid amount is recomputed from its payments, never added to. */
    private function settle(Payment $payment, Purchase|Order|null $bill): void
    {
        // + = the party owes the business: money received lowers it, money paid out raises it. A walk-in has no balance.
        if ($payment->party_id) {
            $change = $payment->payment_direction === 'received' ? -(float) $payment->amount : (float) $payment->amount;
            $this->applyFilters(Party::query(), ['party_id' => $payment->party_id])->increment('balance_amount', $change);
        }

        if (! $bill) {
            return;
        }

        // A purchase or a return is settled by money out, a sale by money in; the opposite rows are reversals.
        $settles = $this->settlingDirection($bill);
        $type = $bill instanceof Purchase ? 'purchase' : 'order';
        $paid = (float) $this->applyFilters(Payment::query(), ['reference_type' => $type, 'reference_id' => $bill->getKey()])
            ->selectRaw("SUM(CASE WHEN payment_direction = '{$settles}' THEN amount ELSE -amount END) AS paid")
            ->value('paid');
        $paid = round($paid, 2);

        $bill->update([
            'paid_amount' => $paid,
            'payment_status' => match (true) {
                $paid <= 0 => 'unpaid',
                $paid >= (float) $bill->grand_total => 'paid',
                default => 'partial',
            },
        ]);

        if ($bill instanceof Order && $bill->order_type === 'sale') {
            $this->syncCommission($bill);
        }
    }

    /**
     * Money in from a paid payment link (signed webhook, no one signed in): on its order while the order still owes that much,
     * otherwise on account, so a link paid after the bill was settled in cash is never lost. The caller has locked the link.
     */
    public function recordLinkPayment(PaymentLink $link, string $gatewayPaymentId): Payment
    {
        $keys = $link->only(['client_id', 'business_id']);
        $order = $link->order_id ? $this->applyFilters(Order::query(), [...$keys, 'order_id' => $link->order_id])->lockForUpdate()->first() : null;
        $fitsOrder = $order
            && $order->status === 'confirmed'
            && round((float) $order->grand_total - (float) $order->paid_amount, 2) >= (float) $link->amount;

        $payment = Payment::query()->create([
            ...$keys,
            'party_id' => $link->party_id,
            'payment_direction' => 'received',
            'reference_type' => $fitsOrder ? 'order' : null,
            'reference_id' => $fitsOrder ? $order->order_id : null,
            'amount' => $link->amount,
            'payment_method' => 'gateway',
            'transaction_reference' => $gatewayPaymentId,
            'idempotency_key' => 'link:'.$link->payment_link_id,
            'payment_date' => now()->toDateString(),
            'remarks' => 'Payment link',
        ]);
        $this->settle($payment, $fitsOrder ? $order : null);

        return $payment;
    }

    /**
     * One payout row for a payable commission (the caller has locked it): money out to the party, the commission paid.
     *
     * @param  array{payment_method: string, transaction_reference?: ?string}  $data
     */
    public function payCommission(Commission $commission, array $data): Payment
    {
        $payment = Payment::query()->create([
            ...$commission->only(['client_id', 'business_id', 'party_id']),
            'payment_direction' => 'paid',
            'reference_type' => 'commission',
            'reference_id' => $commission->commission_id,
            'amount' => $commission->commission_amount,
            'payment_method' => $data['payment_method'],
            'transaction_reference' => $data['transaction_reference'] ?? null,
            'payment_date' => now()->toDateString(),
        ]);
        $this->settle($payment, null);
        $commission->update(['status' => 'paid', 'payment_id' => $payment->payment_id]);

        return $payment;
    }

    /**
     * The order's commission follows its payment: fully paid → payable (the business now owes the party), paid no longer → pending again.
     * Public for the commission and order modules, which call it after changing the amount or the order.
     */
    public function syncCommission(Order $order): void
    {
        $commission = $this->applyFilters(Commission::query(), ['order_id' => $order->order_id, 'status' => ['pending', 'payable']])->lockForUpdate()->first();
        if (! $commission) {
            return;
        }

        $isPaid = $order->status === 'confirmed' && $order->payment_status === 'paid';
        $status = $isPaid ? 'payable' : 'pending';
        if ($status === $commission->status) {
            return;
        }

        // − = the business owes the party.
        $change = $isPaid ? -(float) $commission->commission_amount : (float) $commission->commission_amount;
        $this->applyFilters(Party::query(), ['party_id' => $commission->party_id])->increment('balance_amount', $change);
        $commission->update(['status' => $status]);
    }

    /** A purchase is paid, a sale is received, a return is refunded, and never more than is still due. */
    private function assertFitsBill(Purchase|Order $bill, string $direction, float $amount, string $field = 'amount'): void
    {
        if ($direction !== $this->settlingDirection($bill)) {
            throw ValidationException::withMessages(['payment_direction' => match (true) {
                $bill instanceof Purchase => 'A purchase is paid, not received.',
                $bill->order_type === 'return' => 'A return is refunded, not received.',
                default => 'An order is received; refunds go through a return.',
            }]);
        }

        $due = round((float) $bill->grand_total - (float) $bill->paid_amount, 2);
        if ($amount > $due) {
            throw ValidationException::withMessages([$field => "Only {$due} is still due."]);
        }
    }

    private function settlingDirection(Purchase|Order $bill): string
    {
        return $bill instanceof Purchase || $bill->order_type === 'return' ? 'paid' : 'received';
    }

    /** The customer's own open note, locked, with enough left: its used amount goes up now. */
    private function spendCreditNote(Order $order, int $creditNoteId, float $amount, int $index): int
    {
        $note = $order->customer_party_id
            ? $this->applyFilters(CreditNote::query(), ['business_id' => $order->business_id, 'party_id' => $order->customer_party_id])->lockForUpdate()->find($creditNoteId)
            : null;

        if (! $note || $note->balance() < $amount) {
            throw ValidationException::withMessages(["payments.{$index}.credit_note_id" => $note ? "Only {$note->balance()} is left on this credit note." : 'Pick an open credit note of this customer.']);
        }

        $usedAmount = round((float) $note->used_amount + $amount, 2);
        $note->update(['used_amount' => $usedAmount, 'status' => $usedAmount >= (float) $note->amount ? 'used' : 'open']);

        return $note->credit_note_id;
    }

    /** A received purchase or confirmed order of this business, locked for this transaction; a reversal also finds a cancelled one. */
    private function lockBill(array $keys, string $type, int $billId, bool $mustBeOpen = true): Purchase|Order
    {
        [$model, $openStatus, $label] = $type === 'purchase' ? [Purchase::class, 'received', 'a received purchase'] : [Order::class, 'confirmed', 'a confirmed order'];
        $bill = $this->applyFilters($model::query(), [...$keys, $model === Purchase::class ? 'purchase_id' : 'order_id' => $billId])->lockForUpdate()->first();

        if (! $bill || ($mustBeOpen && $bill->status !== $openStatus)) {
            throw ValidationException::withMessages(['reference_id' => "Pick {$label} of this business."]);
        }

        return $bill;
    }

    private function formatPayment(Payment $payment): array
    {
        return [
            ...$payment->only(['payment_id', 'party_id', 'payment_direction', 'reference_type', 'reference_id', 'amount', 'payment_method', 'transaction_reference', 'reversed_payment_id', 'payment_date', 'remarks']),
            'method_label' => Payment::METHODS[$payment->payment_method] ?? $payment->payment_method,
        ];
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
