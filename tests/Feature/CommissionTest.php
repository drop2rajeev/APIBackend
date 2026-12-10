<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Party;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Commissions: set by owner / partners, owed once the order is fully paid, shrunk by returns, paid out once, hidden from staff without money. */
final class CommissionTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private string $ownerToken;

    private int $shirtId;

    private int $customerId;

    private int $doctorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
        $this->ownerToken = $this->signIn($this->owner);

        // ₹118 with 18% GST (₹100 + ₹18); cost ₹60.
        $this->shirtId = $this->asToken($this->ownerToken)->postJson($this->url('/products'), ['name' => 'Shirt', 'unit' => 'pcs', 'sale_price' => 118, 'tax_rate' => 18])->json('data.product_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), ['product_id' => $this->shirtId, 'warehouse_id' => $this->warehouseId, 'quantity' => 10, 'unit_cost' => 60]);
        $this->customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
        $this->doctorId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Dr Mehta', 'is_referrer' => true, 'is_customer' => false])->json('data.party_id');
    }

    public function test_a_commission_becomes_owed_when_the_order_is_paid_and_is_paid_out_once(): void
    {
        $order = $this->sale(2, 0);

        // 10% of the profit: revenue 200 − cost 120 = 80 → 8.
        $this->asToken($this->ownerToken)->putJson($this->url("/orders/{$order['order_id']}/commission"), [
            'party_id' => $this->doctorId, 'commission_basis' => 'profit', 'commission_rate' => 10,
        ])->assertOk()->assertJsonPath('data.commission_amount', '8.00')->assertJsonPath('data.status', 'pending');
        $this->assertSame('0.00', $this->balanceOf($this->doctorId));

        // Paid in full → payable and owed to the doctor; payout → paid, owed nothing.
        $this->asToken($this->ownerToken)->postJson($this->url('/payments'), [
            'payment_direction' => 'received', 'reference_type' => 'order', 'reference_id' => $order['order_id'], 'amount' => 236, 'payment_method' => 'cash',
        ])->assertCreated();
        $list = $this->asToken($this->ownerToken)->getJson($this->url('/commissions?status=payable'))->assertOk();
        $list->assertJsonPath('data.0.order_no', $order['order_no'])->assertJsonPath('meta.totals.payable.total', 8);
        $this->assertSame('-8.00', $this->balanceOf($this->doctorId));

        $commissionId = $list->json('data.0.commission_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/commissions/pay'), ['commission_ids' => [$commissionId], 'payment_method' => 'upi'])->assertOk();
        $this->assertSame('0.00', $this->balanceOf($this->doctorId));
        $this->asToken($this->ownerToken)->postJson($this->url('/commissions/pay'), ['commission_ids' => [$commissionId], 'payment_method' => 'upi'])
            ->assertJsonValidationErrors('commission_ids');
        $this->asToken($this->ownerToken)->putJson($this->url("/orders/{$order['order_id']}/commission"), [
            'party_id' => $this->doctorId, 'commission_basis' => 'fixed', 'commission_amount' => 5,
        ])->assertConflict();

        // Reversing the payout makes it owed again.
        $payoutId = $this->asToken($this->ownerToken)->getJson($this->url('/payments?direction=paid'))->json('data.0.payment_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/payments/{$payoutId}/reverse"))->assertCreated();
        $this->asToken($this->ownerToken)->getJson($this->url('/commissions'))->assertJsonPath('data.0.status', 'payable');
        $this->assertSame('-8.00', $this->balanceOf($this->doctorId));
    }

    public function test_a_return_shrinks_an_owed_commission_and_a_full_return_cancels_it(): void
    {
        $order = $this->sale(2, 236);
        $this->asToken($this->ownerToken)->putJson($this->url("/orders/{$order['order_id']}/commission"), [
            'party_id' => $this->doctorId, 'commission_basis' => 'fixed', 'commission_amount' => 20,
        ])->assertOk()->assertJsonPath('data.status', 'payable');
        $this->assertSame('-20.00', $this->balanceOf($this->doctorId));

        $this->returnOne($order);
        $this->asToken($this->ownerToken)->getJson($this->url("/orders/{$order['order_id']}"))->assertJsonPath('data.commission.commission_amount', '10.00');
        $this->assertSame('-10.00', $this->balanceOf($this->doctorId));

        $this->returnOne($order);
        $this->asToken($this->ownerToken)->getJson($this->url("/orders/{$order['order_id']}"))->assertJsonPath('data.commission', null);
        $this->assertSame('0.00', $this->balanceOf($this->doctorId));
    }

    public function test_only_owner_and_partners_set_it_and_staff_without_money_never_see_it(): void
    {
        $order = $this->sale(1, 0);
        $nehaToken = $this->signIn($this->neha);

        $this->asToken($nehaToken)->putJson($this->url("/orders/{$order['order_id']}/commission"), [
            'party_id' => $this->doctorId, 'commission_basis' => 'fixed', 'commission_amount' => 5,
        ])->assertForbidden();
        $this->asToken($this->ownerToken)->putJson($this->url("/orders/{$order['order_id']}/commission"), [
            'party_id' => $this->doctorId, 'commission_basis' => 'order_amount', 'commission_rate' => 5,
        ])->assertOk()->assertJsonPath('data.commission_amount', '5.00');

        $this->asToken($nehaToken)->getJson($this->url('/commissions'))->assertForbidden();
        $this->assertArrayNotHasKey('commission', $this->asToken($nehaToken)->getJson($this->url("/orders/{$order['order_id']}"))->json('data'));

        // Removing or cancelling the order ends it.
        $this->asToken($this->ownerToken)->deleteJson($this->url("/orders/{$order['order_id']}/commission"))->assertOk();
        $this->asToken($this->ownerToken)->getJson($this->url('/commissions?status=cancelled'))->assertJsonCount(1, 'data');
    }

    public function test_the_commission_list_costs_the_same_queries_whatever_its_length(): void
    {
        $set = ['party_id' => $this->doctorId, 'commission_basis' => 'fixed', 'commission_amount' => 5];
        $this->asToken($this->ownerToken)->putJson($this->url('/orders/'.$this->sale(1, 0)['order_id'].'/commission'), $set)->assertOk();
        $withOne = $this->queriesOf($this->ownerToken, '/commissions');
        $this->asToken($this->ownerToken)->putJson($this->url('/orders/'.$this->sale(1, 0)['order_id'].'/commission'), $set)->assertOk();

        // Token + user, then totals, commissions, parties, order numbers.
        $this->assertSame($withOne, $this->queriesOf($this->ownerToken, '/commissions'));
        $this->assertSame(6, $withOne);
    }

    private function sale(int $quantity, float $paid): array
    {
        return $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $this->customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => $quantity]],
            'confirm' => true, 'payments' => $paid > 0 ? [['payment_method' => 'cash', 'amount' => $paid]] : [],
        ])->assertCreated()->json('data');
    }

    private function returnOne(array $order): void
    {
        $returnId = $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$order['order_id']}/returns"), [
            'return_reason' => 'not_needed', 'items' => [['order_item_id' => $order['items'][0]['order_item_id'], 'quantity' => 1]],
        ])->assertCreated()->json('data.order_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/approve"))->assertOk();
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/receive"))->assertOk();
    }

    private function balanceOf(int $partyId): string
    {
        return Party::query()->whereKey($partyId)->value('balance_amount');
    }
}
