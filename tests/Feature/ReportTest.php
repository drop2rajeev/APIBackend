<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\PermissionHandler;
use App\Models\Client;
use App\Models\Department;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Dashboard and reports: revenue without GST and net of returns, margin / P&L / GST for money viewers only, a fixed query budget. */
final class ReportTest extends TestCase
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

        // ₹118 with 18% GST (₹100 + ₹18); cost ₹60.
        $this->shirtId = $this->asToken($this->ownerToken)->postJson($this->url('/products'), ['name' => 'Shirt', 'unit' => 'pcs', 'sale_price' => 118, 'tax_rate' => 18])->json('data.product_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), ['product_id' => $this->shirtId, 'warehouse_id' => $this->warehouseId, 'quantity' => 10, 'unit_cost' => 60]);
        $doctorId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Dr Mehta', 'is_referrer' => true, 'is_customer' => false])->json('data.party_id');
        $this->customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Anita', 'referred_by_party_id' => $doctorId])->json('data.party_id');
    }

    public function test_the_dashboard_and_reports_add_up_sales_returns_expenses_and_gst(): void
    {
        // 3 shirts sold, ₹354 owed; 1 comes back; ₹50 rent (no GST).
        $order = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $this->customerId, 'items' => [['product_id' => $this->shirtId, 'quantity' => 3]], 'confirm' => true,
        ])->assertCreated()->json('data');
        $returnId = $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$order['order_id']}/returns"), [
            'return_reason' => 'not_needed', 'items' => [['order_item_id' => $order['items'][0]['order_item_id'], 'quantity' => 1]],
        ])->json('data.order_id');
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/approve"))->assertOk();
        $this->asToken($this->ownerToken)->postJson($this->url("/returns/{$returnId}/receive"))->assertOk();
        $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'business', 'expense_category' => 'Rent', 'amount' => 50, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertCreated();

        // Revenue 300 − 100 = 200; cost 180 − 60 = 120; margin 80; net 80 − 50 = 30.
        $this->asToken($this->ownerToken)->getJson('/api/v1/client/dashboard?period=today')->assertOk()
            ->assertJsonPath('data.sales.orders', 1)->assertJsonPath('data.sales.revenue', 200)->assertJsonPath('data.sales.returns', 118)
            ->assertJsonPath('data.margin', 80)->assertJsonPath('data.expenses', 50)->assertJsonPath('data.net_profit', 30)
            ->assertJsonPath('data.receivable', 236)->assertJsonPath('data.top_products.0.quantity', 2);

        $this->asToken($this->ownerToken)->getJson($this->url('/reports/pnl?period=today'))->assertOk()
            ->assertJsonPath('data.gross_margin', 80)->assertJsonPath('data.expense_total', 50)->assertJsonPath('data.net_profit', 30);
        $this->asToken($this->ownerToken)->getJson($this->url('/reports/gst?period=today'))->assertOk()
            ->assertJsonPath('data.output.0.rate', 18)->assertJsonPath('data.output.0.taxable', 200)->assertJsonPath('data.output_tax', 36)
            ->assertJsonPath('data.input_tax', 0)->assertJsonPath('data.net_payable', 36);
        $this->asToken($this->ownerToken)->getJson($this->url('/reports/stock-valuation'))->assertOk()
            ->assertJsonPath('data.total', 480)->assertJsonPath('data.rows.0.quantity', 8);
        $this->asToken($this->ownerToken)->getJson($this->url('/reports/referrals?period=today'))->assertOk()
            ->assertJsonPath('data.rows.0.referrer_name', 'Dr Mehta')->assertJsonPath('data.rows.0.revenue', 300);
        $this->asToken($this->ownerToken)->getJson($this->url('/reports/dues'))->assertOk()
            ->assertJsonPath('data.receivable.0.name', 'Anita')->assertJsonPath('data.receivable_total', 236);
    }

    public function test_reports_without_money_leave_money_out_and_close_money_tabs(): void
    {
        // Neha moves to Management: Reports = View, no money.
        Employee::query()->update(['department_id' => Department::query()->where('name', 'Management')->value('department_id')]);
        app(PermissionHandler::class)->forgetClient(Client::query()->value('client_id'));
        $nehaToken = $this->signIn($this->neha);

        $dashboard = $this->asToken($nehaToken)->getJson('/api/v1/client/dashboard')->assertOk()->json('data');
        $this->assertArrayNotHasKey('margin', $dashboard);
        $this->assertArrayNotHasKey('net_profit', $dashboard);
        $this->asToken($nehaToken)->getJson($this->url('/reports/pnl'))->assertForbidden();
        $this->asToken($nehaToken)->getJson($this->url('/reports/gst'))->assertForbidden();
        $this->assertArrayNotHasKey('payable', $this->asToken($nehaToken)->getJson($this->url('/reports/dues'))->assertOk()->json('data'));
        $this->asToken($nehaToken)->getJson('/api/v1/client/dashboard?business_id=999999')->assertForbidden();
    }

    public function test_the_dashboard_costs_a_fixed_number_of_queries(): void
    {
        // Token + user + access, then sales by day, dues, expenses, commission, low stock, held bills, top products.
        DB::enableQueryLog();
        $this->asToken($this->ownerToken)->getJson('/api/v1/client/dashboard?period=7d')->assertOk();
        $this->assertLessThanOrEqual(11, count(DB::getQueryLog()));
    }
}
