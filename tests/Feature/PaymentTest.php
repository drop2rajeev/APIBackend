<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Party;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Payments: part payments against a purchase, money on account, retries that never pay twice, reversals, and money out hidden without money access. */
final class PaymentTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
    }

    public function test_part_payments_settle_a_purchase_and_a_reversal_undoes_one(): void
    {
        $token = $this->signIn($this->owner);
        [$vendorId, $purchaseId] = $this->receivedPurchase($token, 1000);

        $pay = ['payment_direction' => 'paid', 'reference_type' => 'purchase', 'reference_id' => $purchaseId, 'payment_method' => 'upi'];
        $first = $this->asToken($token)->postJson($this->url('/payments'), [...$pay, 'amount' => 400])->assertCreated()->json('data.payment_id');
        $this->assertPurchase($token, $purchaseId, '400.00', 'partial');

        $this->asToken($token)->postJson($this->url('/payments'), [...$pay, 'amount' => 700])->assertJsonValidationErrors('amount');
        $this->asToken($token)->postJson($this->url('/payments'), [...$pay, 'amount' => 600])->assertCreated();
        $this->assertPurchase($token, $purchaseId, '1000.00', 'paid');
        $this->assertSame('0.00', Party::query()->whereKey($vendorId)->value('balance_amount'));

        // Reversing the first payment reopens 400 on the bill and with the vendor; it cannot be reversed twice.
        $this->asToken($token)->postJson($this->url("/payments/{$first}/reverse"))
            ->assertCreated()
            ->assertJsonPath('data.payment_direction', 'received')
            ->assertJsonPath('data.reversed_payment_id', $first);
        $this->assertPurchase($token, $purchaseId, '600.00', 'partial');
        $this->assertSame('-400.00', Party::query()->whereKey($vendorId)->value('balance_amount'));
        $this->asToken($token)->postJson($this->url("/payments/{$first}/reverse"))->assertConflict();
    }

    public function test_a_retried_request_with_the_same_key_records_one_payment(): void
    {
        $token = $this->signIn($this->owner);
        $customerId = $this->asToken($token)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
        $key = (string) Str::uuid();
        $receive = ['payment_direction' => 'received', 'party_id' => $customerId, 'amount' => 250, 'payment_method' => 'cash'];

        $first = $this->asToken($token)->withHeader('Idempotency-Key', $key)->postJson($this->url('/payments'), $receive)->assertCreated()->json('data.payment_id');
        $again = $this->asToken($token)->withHeader('Idempotency-Key', $key)->postJson($this->url('/payments'), $receive)->assertOk()->json('data.payment_id');

        $this->assertSame($first, $again);
        $this->assertSame('-250.00', Party::query()->whereKey($customerId)->value('balance_amount'));
    }

    public function test_without_money_access_only_money_in_is_seen_and_recorded(): void
    {
        $ownerToken = $this->signIn($this->owner);
        [, $purchaseId] = $this->receivedPurchase($ownerToken, 300);
        $this->asToken($ownerToken)->postJson($this->url('/payments'), [
            'payment_direction' => 'paid', 'reference_type' => 'purchase', 'reference_id' => $purchaseId, 'amount' => 300, 'payment_method' => 'bank',
        ])->assertCreated();

        // Sales counter: Payments = edit, no money.
        $nehaToken = $this->signIn($this->neha);
        $customerId = $this->asToken($nehaToken)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
        $this->asToken($nehaToken)->postJson($this->url('/payments'), [
            'payment_direction' => 'received', 'party_id' => $customerId, 'amount' => 100, 'payment_method' => 'cash',
        ])->assertCreated();
        $this->asToken($nehaToken)->postJson($this->url('/payments'), [
            'payment_direction' => 'paid', 'party_id' => $customerId, 'amount' => 100, 'payment_method' => 'cash',
        ])->assertForbidden();

        $this->asToken($nehaToken)->getJson($this->url('/payments'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_direction', 'received');
        $summary = $this->asToken($nehaToken)->getJson($this->url('/payments/summary'))->assertOk()->json('data');
        $this->assertArrayNotHasKey('paid', $summary);
        $this->asToken($ownerToken)->getJson($this->url('/payments/summary'))->assertOk()->assertJsonPath('data.net', -200);

        // Reversing needs Approve.
        $this->asToken($nehaToken)->postJson($this->url('/payments/1/reverse'))->assertForbidden();
    }

    public function test_the_payment_list_costs_the_same_queries_whatever_its_length(): void
    {
        $token = $this->signIn($this->owner);
        $customerId = $this->asToken($token)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
        $receive = ['payment_direction' => 'received', 'party_id' => $customerId, 'amount' => 10, 'payment_method' => 'cash'];

        $this->asToken($token)->postJson($this->url('/payments'), $receive)->assertCreated();
        $withOne = $this->queriesOf($token, '/payments');
        $this->asToken($token)->postJson($this->url('/payments'), $receive)->assertCreated();
        $this->asToken($token)->postJson($this->url('/payments'), $receive)->assertCreated();

        // Token + user, then payments, their people, parties; bill numbers only when the page holds bills.
        $this->assertSame($withOne, $this->queriesOf($token, '/payments'));
        $this->assertSame(5, $withOne);
    }

    /** @return array{0: int, 1: int} vendor id and a received purchase worth $total (no GST) */
    private function receivedPurchase(string $token, float $total): array
    {
        $vendorId = $this->asToken($token)->postJson($this->url('/vendors'), ['name' => 'Cipla'])->json('data.party_id');
        $productId = $this->asToken($token)->postJson($this->url('/products'), ['name' => 'Gauze', 'unit' => 'pcs', 'sale_price' => 50, 'tax_rate' => 0])->json('data.product_id');

        $purchaseId = $this->asToken($token)->postJson($this->url('/purchases'), [
            'supplier_party_id' => $vendorId,
            'warehouse_id' => $this->warehouseId,
            'items' => [['product_id' => $productId, 'quantity' => 10, 'unit_price' => $total / 10]],
        ])->json('data.purchase_id');
        $this->asToken($token)->postJson($this->url("/purchases/{$purchaseId}/receive"))->assertOk();

        return [$vendorId, $purchaseId];
    }

    private function assertPurchase(string $token, int $purchaseId, string $paid, string $status): void
    {
        $this->asToken($token)->getJson($this->url("/purchases/{$purchaseId}"))
            ->assertJsonPath('data.paid_amount', $paid)
            ->assertJsonPath('data.payment_status', $status);
    }
}
