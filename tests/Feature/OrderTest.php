<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Party;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Sales: GST worked back from counter prices, held bills, confirm with stock out at cost, walk-in pays in full, cancel puts everything back. */
final class OrderTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private string $ownerToken;

    private int $shirtId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
        $this->ownerToken = $this->signIn($this->owner);

        // ₹118 with 18% GST: ₹100 + ₹18; 10 in stock at ₹60.
        $this->shirtId = $this->addProduct('Cotton shirt', 118, 18);
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), [
            'product_id' => $this->shirtId, 'warehouse_id' => $this->warehouseId, 'quantity' => 10, 'unit_cost' => 60,
        ])->assertCreated();
    }

    public function test_a_walk_in_sale_works_gst_back_from_the_price_takes_stock_out_and_must_be_paid_in_full(): void
    {
        $sale = [
            'warehouse_id' => $this->warehouseId,
            'discount_amount' => 10,
            'items' => [['product_id' => $this->shirtId, 'quantity' => 2]],
            'confirm' => true,
        ];

        $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [...$sale, 'payments' => [['payment_method' => 'cash', 'amount' => 200]]])
            ->assertJsonValidationErrors('payments');

        // 2 × 118 − 10 = 226 paid: 191.53 taxable + 34.47 GST; the discount without GST is 200 − 191.53.
        $order = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            ...$sale,
            'payments' => [['payment_method' => 'cash', 'amount' => 100], ['payment_method' => 'upi', 'amount' => 126, 'transaction_reference' => 'UTR1']],
        ])->assertCreated();

        $order->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.customer_name', 'Walk-in')
            ->assertJsonPath('data.subtotal', '200.00')
            ->assertJsonPath('data.discount_amount', '8.47')
            ->assertJsonPath('data.tax_total', '34.47')
            ->assertJsonPath('data.grand_total', '226.00')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.cost_total', '120.00')
            ->assertJsonPath('data.margin', 71.53)
            ->assertJsonPath('data.items.0.unit_cost', '60.00')
            ->assertJsonPath('data.items.0.price_with_tax', 118);
        $this->assertMatchesRegularExpression('#^ORD/\d{4}-\d{2}/0001$#', $order->json('data.order_no'));

        $this->asToken($this->ownerToken)->getJson($this->url("/products/{$this->shirtId}"))->assertJsonPath('data.total_stock_quantity', '8.000');
        $this->asToken($this->ownerToken)->getJson('/api/v1/client/settings')->assertJsonPath('data.company.can_change_fy', false);

        // More than the stock is refused and nothing is sold.
        $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 9]], 'confirm' => true,
            'payments' => [['payment_method' => 'cash', 'amount' => 1062]],
        ])->assertJsonValidationErrors('quantity');
        $this->asToken($this->ownerToken)->getJson($this->url('/orders'))->assertJsonCount(1, 'data');
    }

    public function test_a_held_bill_is_resumed_and_confirmed_on_credit_and_staff_never_see_cost(): void
    {
        $nehaToken = $this->signIn($this->neha);
        $customerId = $this->asToken($nehaToken)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');

        $held = $this->asToken($nehaToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'hold_label' => 'Token 7', 'items' => [['product_id' => $this->shirtId, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.order_no', null);
        $orderId = $held->json('data.order_id');
        $this->assertArrayNotHasKey('cost_total', $held->json('data'));

        $this->asToken($nehaToken)->getJson($this->url('/orders?status=draft&q=token'))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.name', 'Neha Gupta');

        // Resumed: a customer is added, one more shirt, confirmed with ₹100 now; the rest is owed.
        $confirmed = $this->asToken($nehaToken)->putJson($this->url("/orders/{$orderId}"), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $customerId,
            'items' => [['product_id' => $this->shirtId, 'quantity' => 2]],
            'confirm' => true, 'payments' => [['payment_method' => 'cash', 'amount' => 100]],
        ])->assertOk();
        $confirmed->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.customer_name', 'Anita')
            ->assertJsonPath('data.payment_status', 'partial')
            ->assertJsonPath('data.party_info.name', 'Anita');
        $this->assertArrayNotHasKey('unit_cost', $confirmed->json('data.items.0'));
        $this->assertSame('136.00', Party::query()->whereKey($customerId)->value('balance_amount'));

        // The rest is received later on the Payments page.
        $this->asToken($nehaToken)->postJson($this->url('/payments'), [
            'payment_direction' => 'received', 'reference_type' => 'order', 'reference_id' => $orderId, 'amount' => 136, 'payment_method' => 'upi',
        ])->assertCreated();
        $this->asToken($nehaToken)->getJson($this->url("/orders/{$orderId}"))->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame('0.00', Party::query()->whereKey($customerId)->value('balance_amount'));

        // A confirmed bill no longer changes; discarding a held bill needs Approve on Sales.
        $this->asToken($nehaToken)->putJson($this->url("/orders/{$orderId}"), ['warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 1]]])
            ->assertConflict();
        $otherId = $this->asToken($nehaToken)->postJson($this->url('/orders'), ['warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 1]]])
            ->json('data.order_id');
        $this->asToken($nehaToken)->postJson($this->url("/orders/{$otherId}/cancel"))->assertForbidden();
        $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$otherId}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_cancelling_a_confirmed_order_needs_its_payments_reversed_and_puts_stock_and_dues_back(): void
    {
        $customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
        $order = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 3]],
            'confirm' => true, 'payments' => [['payment_method' => 'cash', 'amount' => 50]],
        ])->assertCreated()->json('data');

        $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$order['order_id']}/cancel"))->assertConflict();

        $paymentId = $this->asToken($this->ownerToken)->getJson($this->url("/payments?order_id={$order['order_id']}"))->json('data.0.payment_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/payments/{$paymentId}/reverse"))->assertCreated();
        $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$order['order_id']}/cancel"))->assertOk()->assertJsonPath('data.order_no', $order['order_no']);

        $this->asToken($this->ownerToken)->getJson($this->url("/products/{$this->shirtId}"))
            ->assertJsonPath('data.total_stock_quantity', '10.000')
            ->assertJsonPath('data.cost_price', '60.00');
        $this->assertSame('0.00', Party::query()->whereKey($customerId)->value('balance_amount'));
        $this->asToken($this->ownerToken)->getJson($this->url("/orders/{$order['order_id']}/history"))->assertJsonPath('data.0.action', 'cancelled');
    }

    public function test_a_batch_tracked_product_sells_from_the_batch_that_expires_first(): void
    {
        $medicineId = $this->addProduct('Amoxicillin', 112, 12, true);
        // Opening stock in the later batch, then a purchase brings the sooner one.
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), [
            'product_id' => $medicineId, 'warehouse_id' => $this->warehouseId, 'quantity' => 5, 'unit_cost' => 50, 'batch_number' => 'AMX-LATE', 'expiry_date' => '2028-06-30',
        ])->assertCreated();
        $vendorId = $this->asToken($this->ownerToken)->postJson($this->url('/vendors'), ['name' => 'Cipla'])->json('data.party_id');
        $purchaseId = $this->asToken($this->ownerToken)->postJson($this->url('/purchases'), [
            'supplier_party_id' => $vendorId, 'warehouse_id' => $this->warehouseId,
            'items' => [['product_id' => $medicineId, 'quantity' => 5, 'unit_price' => 50, 'batch_number' => 'AMX-SOON', 'expiry_date' => '2027-01-31']],
        ])->json('data.purchase_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/purchases/{$purchaseId}/receive"))->assertOk();

        $order = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $medicineId, 'quantity' => 2]],
            'confirm' => true, 'payments' => [['payment_method' => 'cash', 'amount' => 224]],
        ])->assertCreated();

        $batches = collect($this->asToken($this->ownerToken)->getJson($this->url("/products/{$medicineId}"))->json('data.batches'))->pluck('quantity', 'batch_number');
        $this->assertSame('3.000', $batches['AMX-SOON']);
        $this->assertSame('5.000', $batches['AMX-LATE']);
        $this->assertNotNull($order->json('data.items.0.product_batch_id'));
    }

    public function test_the_order_list_costs_the_same_queries_whatever_its_length(): void
    {
        $customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Anita'])->json('data.party_id');
        $bill = ['warehouse_id' => $this->warehouseId, 'customer_party_id' => $customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 1]]];

        $this->asToken($this->ownerToken)->postJson($this->url('/orders'), $bill)->assertCreated();
        $withOne = $this->queriesOf($this->ownerToken, '/orders');
        $this->asToken($this->ownerToken)->postJson($this->url('/orders'), $bill)->assertCreated();
        $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [...$bill, 'confirm' => true])->assertCreated();

        // Token + user, then orders, the people who made them, the customers.
        $this->assertSame($withOne, $this->queriesOf($this->ownerToken, '/orders'));
        $this->assertSame(5, $withOne);
    }

    private function addProduct(string $name, float $salePrice, float $taxRate, bool $tracksBatch = false): int
    {
        return $this->asToken($this->ownerToken)->postJson($this->url('/products'), [
            'name' => $name, 'unit' => 'pcs', 'sale_price' => $salePrice, 'tax_rate' => $taxRate, 'track_batch' => $tracksBatch,
        ])->assertCreated()->json('data.product_id');
    }
}
