<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Purchases: drafts, receiving at landed cost into stock, numbering per financial year, money hidden without money access. */
final class PurchaseTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private int $vendorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();

        $this->vendorId = $this->asToken($this->signIn($this->owner))
            ->postJson($this->url('/vendors'), ['name' => 'Cipla Distributors', 'gstin' => '27ABCDE1234F1Z5'])
            ->json('data.party_id');
    }

    public function test_receiving_spreads_charges_into_landed_cost_numbers_the_purchase_and_owes_the_supplier(): void
    {
        $token = $this->signIn($this->owner);
        $paracetamol = $this->addProduct($token, 'Paracetamol', 12);
        $bandage = $this->addProduct($token, 'Bandage', 5);

        // 10 × 20 + 5 × 40 = 400; freight 60, discount 20 → +40 spread by value: +20 each line.
        $draft = $this->asToken($token)->postJson($this->url('/purchases'), [
            'supplier_party_id' => $this->vendorId,
            'warehouse_id' => $this->warehouseId,
            'supplier_invoice_no' => 'CIP-889',
            'other_charges_amount' => 60,
            'discount_amount' => 20,
            'items' => [
                ['product_id' => $paracetamol, 'quantity' => 10, 'unit_price' => 20],
                ['product_id' => $bandage, 'quantity' => 5, 'unit_price' => 40],
            ],
        ])->assertCreated();
        $draft->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.purchase_no', null)
            ->assertJsonPath('data.subtotal', '400.00')
            ->assertJsonPath('data.tax_total', '34.00')
            ->assertJsonPath('data.grand_total', '474.00');
        $purchaseId = $draft->json('data.purchase_id');

        $received = $this->asToken($token)->postJson($this->url("/purchases/{$purchaseId}/receive"))->assertOk();
        $received->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.items.0.landed_cost', '22.00')
            ->assertJsonPath('data.items.1.landed_cost', '44.00');
        $this->assertMatchesRegularExpression('#^PUR/\d{4}-\d{2}/0001$#', $received->json('data.purchase_no'));

        // Stock and cost came in; the supplier is owed the total.
        $product = $this->asToken($token)->getJson($this->url("/products/{$paracetamol}"))->assertOk();
        $product->assertJsonPath('data.total_stock_quantity', '10.000')->assertJsonPath('data.cost_price', '22.00');
        $this->assertSame('-474.00', Party::query()->whereKey($this->vendorId)->value('balance_amount'));

        // Received means final; the next one takes the next number; the financial year start is now locked.
        $this->asToken($token)->postJson($this->url("/purchases/{$purchaseId}/receive"))->assertConflict();
        $this->asToken($token)->putJson($this->url("/purchases/{$purchaseId}"), [
            'supplier_party_id' => $this->vendorId, 'warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $bandage, 'quantity' => 1]],
        ])->assertConflict();
        $second = $this->asToken($token)->postJson($this->url('/purchases'), [
            'supplier_party_id' => $this->vendorId, 'warehouse_id' => $this->warehouseId,
            'items' => [['product_id' => $bandage, 'quantity' => 1, 'unit_price' => 40]],
        ])->json('data.purchase_id');
        $this->assertStringEndsWith('/0002', $this->asToken($token)->postJson($this->url("/purchases/{$second}/receive"))->json('data.purchase_no'));
        $this->asToken($token)->getJson('/api/v1/client/settings')->assertOk()->assertJsonPath('data.company.can_change_fy', false);
        $this->asToken($token)->putJson('/api/v1/client/settings/company', ['fy_start_month' => 1])->assertConflict();
    }

    public function test_someone_without_money_access_drafts_quantities_and_never_sees_or_sets_rates(): void
    {
        $ownerToken = $this->signIn($this->owner);
        $productId = $this->addProduct($ownerToken, 'Paracetamol', 12);

        // Warehouse department: Purchases = edit, no money.
        $ravi = User::factory()->create(['email' => 'ravi@example.test']);
        $this->asToken($ownerToken)->postJson($this->url('/employees'), [
            'email' => 'ravi@example.test',
            'role' => 'employee',
            'department_id' => Department::query()->where('name', 'Warehouse')->value('department_id'),
        ])->assertCreated();
        $raviToken = $this->signIn($ravi);
        $employeeId = Employee::query()->where('email', 'ravi@example.test')->value('employee_id');
        $this->asToken($raviToken)->postJson("/api/v1/client/invites/{$employeeId}/accept")->assertOk();
        $raviToken = $this->signIn($ravi);

        $draft = $this->asToken($raviToken)->postJson($this->url('/purchases'), [
            'supplier_party_id' => $this->vendorId,
            'warehouse_id' => $this->warehouseId,
            'other_charges_amount' => 500,
            'items' => [['product_id' => $productId, 'quantity' => 10, 'unit_price' => 999]],
        ])->assertCreated();
        $this->assertArrayNotHasKey('grand_total', $draft->json('data'));
        $this->assertArrayNotHasKey('unit_price', $draft->json('data.items.0'));
        $purchaseId = $draft->json('data.purchase_id');

        // The rates they sent were ignored; receiving waits for someone with money access.
        $this->asToken($ownerToken)->getJson($this->url("/purchases/{$purchaseId}"))
            ->assertJsonPath('data.items.0.unit_price', '0.00')
            ->assertJsonPath('data.other_charges_amount', '0.00');
        $this->asToken($raviToken)->postJson($this->url("/purchases/{$purchaseId}/receive"))->assertForbidden();

        // A date other than today needs Approve on Purchases.
        $this->asToken($raviToken)->postJson($this->url('/purchases'), [
            'supplier_party_id' => $this->vendorId, 'warehouse_id' => $this->warehouseId, 'purchase_date' => now()->subDay()->toDateString(),
            'items' => [['product_id' => $productId, 'quantity' => 1]],
        ])->assertJsonValidationErrors('purchase_date');

        // Sales counter has no Purchases area.
        $this->asToken($this->signIn($this->neha))->getJson($this->url('/purchases'))->assertForbidden();
    }

    public function test_a_batch_tracked_line_needs_its_batch_and_a_draft_can_be_cancelled(): void
    {
        $token = $this->signIn($this->owner);
        $productId = $this->addProduct($token, 'Amoxicillin', 12, true);
        $base = ['supplier_party_id' => $this->vendorId, 'warehouse_id' => $this->warehouseId];

        $this->asToken($token)->postJson($this->url('/purchases'), [...$base, 'items' => [['product_id' => $productId, 'quantity' => 5, 'unit_price' => 10]]])
            ->assertJsonValidationErrors('items.0.batch_number');

        $purchaseId = $this->asToken($token)->postJson($this->url('/purchases'), [
            ...$base,
            'items' => [['product_id' => $productId, 'quantity' => 5, 'unit_price' => 10, 'batch_number' => 'AMX-1', 'expiry_date' => '2027-12-31']],
        ])->assertCreated()->json('data.purchase_id');
        $this->asToken($token)->postJson($this->url("/purchases/{$purchaseId}/receive"))->assertOk();
        $this->asToken($token)->getJson($this->url("/products/{$productId}"))->assertJsonPath('data.batches.0.batch_number', 'AMX-1');

        $draftId = $this->asToken($token)->postJson($this->url('/purchases'), [
            ...$base, 'items' => [['product_id' => $productId, 'quantity' => 1, 'batch_number' => 'AMX-2']],
        ])->json('data.purchase_id');
        $this->asToken($token)->postJson($this->url("/purchases/{$draftId}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->asToken($token)->getJson($this->url('/purchases?status=received'))->assertOk()->assertJsonCount(1, 'data');
        $this->asToken($token)->getJson($this->url("/purchases/{$purchaseId}/history"))->assertOk()->assertJsonPath('data.0.action', 'received');
    }

    public function test_the_purchase_list_costs_the_same_queries_whatever_its_length(): void
    {
        $token = $this->signIn($this->owner);
        $productId = $this->addProduct($token, 'Paracetamol', 12);
        $draft = ['supplier_party_id' => $this->vendorId, 'warehouse_id' => $this->warehouseId, 'items' => [['product_id' => $productId, 'quantity' => 1, 'unit_price' => 5]]];

        $this->asToken($token)->postJson($this->url('/purchases'), $draft)->assertCreated();
        $withOne = $this->queriesOf($token, '/purchases');
        $this->asToken($token)->postJson($this->url('/purchases'), $draft)->assertCreated();
        $this->asToken($token)->postJson($this->url('/purchases'), $draft)->assertCreated();

        // Token + user, then purchases, their vendors, the warehouses.
        $this->assertSame($withOne, $this->queriesOf($token, '/purchases'));
        $this->assertSame(5, $withOne);
    }

    private function addProduct(string $token, string $name, float $taxRate, bool $tracksBatch = false): int
    {
        return $this->asToken($token)->postJson($this->url('/products'), [
            'name' => $name, 'unit' => 'pcs', 'sale_price' => 50, 'tax_rate' => $taxRate, 'track_batch' => $tracksBatch,
        ])->assertCreated()->json('data.product_id');
    }
}
