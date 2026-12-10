<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Party;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Returns: request → approve → receive (stock back at sale cost) → refund by cash, on account or as a credit note spent later. */
final class ReturnTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private string $ownerToken;

    private int $shirtId;

    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
        $this->ownerToken = $this->signIn($this->owner);

        // ₹118 with 18% GST; 10 in stock at ₹60.
        $this->shirtId = $this->asToken($this->ownerToken)->postJson($this->url('/products'), [
            'name' => 'Cotton shirt', 'unit' => 'pcs', 'sale_price' => 118, 'tax_rate' => 18,
        ])->json('data.product_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), [
            'product_id' => $this->shirtId, 'warehouse_id' => $this->warehouseId, 'quantity' => 10, 'unit_cost' => 60,
        ])->assertCreated();
        $this->customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
    }

    public function test_a_paid_sale_comes_back_through_every_step_and_is_refunded_in_cash(): void
    {
        $sale = $this->sell(2, 236);
        $nehaToken = $this->signIn($this->neha);

        $return = $this->asToken($nehaToken)->postJson($this->url("/orders/{$sale['order_id']}/returns"), [
            'return_reason' => 'wrong_item', 'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'quantity' => 1]],
        ])->assertCreated();
        $return->assertJsonPath('data.return_status', 'requested')
            ->assertJsonPath('data.grand_total', '118.00')
            ->assertJsonPath('data.sale_order_no', $sale['order_no']);
        $returnId = $return->json('data.order_id');

        // Only what is left can come back; the counter cannot approve.
        $this->asToken($nehaToken)->postJson($this->url("/orders/{$sale['order_id']}/returns"), [
            'return_reason' => 'not_needed', 'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'quantity' => 2]],
        ])->assertJsonValidationErrors('items.0.quantity');
        $this->asToken($nehaToken)->postJson($this->url("/returns/{$returnId}/approve"))->assertForbidden();
        $this->asToken($nehaToken)->postJson($this->url("/returns/{$returnId}/receive"))->assertConflict();

        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/approve"))->assertOk();
        $this->asToken($nehaToken)->postJson($this->url("/returns/{$returnId}/receive"))->assertOk()->assertJsonPath('data.return_status', 'received');
        $this->asToken($this->ownerToken)->getJson($this->url("/products/{$this->shirtId}"))
            ->assertJsonPath('data.total_stock_quantity', '9.000')
            ->assertJsonPath('data.cost_price', '60.00');
        $this->assertSame('-118.00', Party::query()->whereKey($this->customerId)->value('balance_amount'));

        $this->asToken($nehaToken)->postJson($this->url("/returns/{$returnId}/refund"), ['refund_method' => 'cash'])
            ->assertOk()
            ->assertJsonPath('data.return_status', 'refunded')
            ->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame('0.00', Party::query()->whereKey($this->customerId)->value('balance_amount'));

        // The sale's timeline tells the whole story; a sale with returns is not cancelled.
        $actions = collect($this->asToken($this->ownerToken)->getJson($this->url("/orders/{$sale['order_id']}/history"))->json('data'))->pluck('action');
        $this->assertSame(['refunded', 'return_received', 'return_approved', 'return_requested'], $actions->take(4)->all());
        $this->asToken($this->ownerToken)->getJson($this->url("/orders/{$sale['order_id']}"))->assertJsonPath('data.items.0.returned_quantity', 1);
    }

    public function test_an_unpaid_sale_is_settled_on_account_and_cash_beyond_what_was_paid_is_refused(): void
    {
        $sale = $this->sell(1, 0);
        $returnId = $this->returnAndReceive($sale, 1, false);

        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/refund"), ['refund_method' => 'cash'])->assertJsonValidationErrors('refund_method');
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/refund"), ['refund_method' => 'account'])->assertOk();

        // Damaged goods are written off: the stock stays out; the customer no longer owes the shirt.
        $this->asToken($this->ownerToken)->getJson($this->url("/products/{$this->shirtId}"))->assertJsonPath('data.total_stock_quantity', '9.000');
        $this->assertSame('0.00', Party::query()->whereKey($this->customerId)->value('balance_amount'));
    }

    public function test_a_credit_note_from_a_return_is_spent_in_part_on_the_next_sale_and_comes_back_on_reversal(): void
    {
        $sale = $this->sell(2, 236);
        $returnId = $this->returnAndReceive($sale, 2, true);
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/refund"), ['refund_method' => 'credit_note'])->assertOk();

        $note = $this->asToken($this->ownerToken)->getJson($this->url("/credit-notes?party_id={$this->customerId}&status=open"))->assertJsonCount(1, 'data')->json('data.0');
        $this->assertMatchesRegularExpression('#^CN/\d{4}-\d{2}/0001$#', $note['credit_note_no']);
        $this->assertSame(236, $note['balance']);
        $this->assertSame('0.00', Party::query()->whereKey($this->customerId)->value('balance_amount'));

        // Next sale ₹118: ₹100 from the note.
        $next = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $this->customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 1]],
            'confirm' => true, 'payments' => [['payment_method' => 'credit_note', 'credit_note_id' => $note['credit_note_id'], 'amount' => 100]],
        ])->assertCreated()->json('data');
        $this->assertSame(136, $this->noteBalance());
        $this->assertSame('18.00', Party::query()->whereKey($this->customerId)->value('balance_amount'));

        // More than is left is refused; reversing the payment puts the credit back.
        $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $this->customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 2]],
            'confirm' => true, 'payments' => [['payment_method' => 'credit_note', 'credit_note_id' => $note['credit_note_id'], 'amount' => 200]],
        ])->assertJsonValidationErrors('payments.0.credit_note_id');
        $paymentId = $this->asToken($this->ownerToken)->getJson($this->url("/payments?order_id={$next['order_id']}"))->json('data.0.payment_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/payments/{$paymentId}/reverse"))->assertCreated();
        $this->assertSame(236, $this->noteBalance());
    }

    public function test_credit_notes_by_hand_need_approve_and_a_walk_in_is_refunded_only_in_money(): void
    {
        $this->asToken($this->signIn($this->neha))->postJson($this->url('/credit-notes'), ['party_id' => $this->customerId, 'amount' => 50])->assertForbidden();
        $this->asToken($this->ownerToken)->postJson($this->url('/credit-notes'), ['party_id' => $this->customerId, 'amount' => 50, 'expires_on' => now()->addMonth()->toDateString()])
            ->assertCreated()
            ->assertJsonPath('data.source', 'manual');

        $walkIn = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 1]],
            'confirm' => true, 'payments' => [['payment_method' => 'cash', 'amount' => 118]],
        ])->json('data');
        $returnId = $this->returnAndReceive($walkIn, 1, true);
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/refund"), ['refund_method' => 'credit_note'])->assertJsonValidationErrors('refund_method');
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/refund"), ['refund_method' => 'bank', 'transaction_reference' => 'UTR9'])->assertOk();
    }

    public function test_the_return_list_costs_the_same_queries_whatever_its_length(): void
    {
        $sale = $this->sell(3, 0);
        $request = ['return_reason' => 'damaged', 'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'quantity' => 1]]];

        $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$sale['order_id']}/returns"), $request)->assertCreated();
        $withOne = $this->queriesOf($this->ownerToken, '/returns');
        $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$sale['order_id']}/returns"), $request)->assertCreated();

        // Token + user, then returns, their people, the sales they return.
        $this->assertSame($withOne, $this->queriesOf($this->ownerToken, '/returns'));
        $this->assertSame(5, $withOne);
    }

    /** A confirmed sale of shirts to Anita with $paid taken now. */
    private function sell(int $quantity, float $paid): array
    {
        return $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $this->customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => $quantity]],
            'confirm' => true, 'payments' => $paid > 0 ? [['payment_method' => 'cash', 'amount' => $paid]] : [],
        ])->assertCreated()->json('data');
    }

    private function returnAndReceive(array $sale, int $quantity, bool $isRestocked): int
    {
        $returnId = $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$sale['order_id']}/returns"), [
            'return_reason' => 'damaged', 'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'quantity' => $quantity, 'is_restocked' => $isRestocked]],
        ])->assertCreated()->json('data.order_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/approve"))->assertOk();
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/receive"))->assertOk();

        return $returnId;
    }

    private function noteBalance(): float|int
    {
        return $this->asToken($this->ownerToken)->getJson($this->url("/credit-notes?party_id={$this->customerId}"))->json('data.0.balance');
    }
}
