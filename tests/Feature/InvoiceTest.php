<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\TemplateHandler;
use App\Services\Client\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Invoices: one per confirmed order in its own series, GST split by place of supply, printed through the template with the copyright outside it. */
final class InvoiceTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private string $ownerToken;

    private int $shirtId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
        $this->ownerToken = $this->signIn($this->owner);

        $this->shirtId = $this->asToken($this->ownerToken)->postJson($this->url('/products'), [
            'name' => 'Cotton <b>shirt</b>', 'unit' => 'pcs', 'sale_price' => 118, 'tax_rate' => 18, 'hsn_code' => '6205',
        ])->json('data.product_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), [
            'product_id' => $this->shirtId, 'warehouse_id' => $this->warehouseId, 'quantity' => 10, 'unit_cost' => 60,
        ])->assertCreated();
    }

    public function test_a_confirmed_order_gets_an_invoice_that_prints_cgst_and_sgst_inside_the_state(): void
    {
        $draft = $this->sale(['confirm' => false]);
        $this->assertNull($draft['invoice']);

        $order = $this->sale();
        $this->assertMatchesRegularExpression('#^INV/\d{4}-\d{2}/0001$#', $order['invoice']['invoice_no']);

        $document = $this->asToken($this->signIn($this->neha))->getJson($this->url("/invoices/{$order['invoice']['invoice_id']}/document"))->assertOk()->json('data.html');

        $this->assertStringContainsString('TAX INVOICE', $document);
        $this->assertStringContainsString($order['order_no'], $document);
        $this->assertStringContainsString('CGST', $document);
        $this->assertStringNotContainsString('IGST', $document);
        $this->assertStringContainsString('Indian Rupees Two Hundred Thirty Six Only', $document);
        // Values are escaped: a product name can never inject markup.
        $this->assertStringContainsString('Cotton &lt;b&gt;shirt&lt;/b&gt;', $document);
        $this->assertStringContainsString((string) config('app.copyright'), $document);
    }

    public function test_a_delivery_to_another_state_is_igst_and_a_cancelled_order_keeps_its_invoice_number(): void
    {
        $customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), [
            'name' => 'Anita',
            'address' => ['address_line1' => 'MI Road', 'city' => 'Jaipur', 'state_code' => '08', 'pincode' => '302001'],
        ])->assertCreated()->json('data.party_id');
        $addressId = $this->asToken($this->ownerToken)->getJson($this->url("/customers/{$customerId}"))->json('data.addresses.0.party_address_id');

        $order = $this->sale([
            'customer_party_id' => $customerId, 'delivery_method' => 'delivery', 'delivery_address_id' => $addressId, 'shipping_charge' => 50, 'payments' => [],
        ]);
        $document = $this->asToken($this->ownerToken)->getJson($this->url("/invoices/{$order['invoice']['invoice_id']}/document"))->json('data.html');
        $this->assertStringContainsString('IGST', $document);
        $this->assertStringContainsString('Rajasthan (08)', $document);

        $this->asToken($this->ownerToken)->postJson($this->url("/orders/{$order['order_id']}/cancel"))->assertOk()
            ->assertJsonPath('data.invoice.status', 'cancelled')
            ->assertJsonPath('data.invoice.invoice_no', $order['invoice']['invoice_no']);
        $this->assertStringContainsString('CANCELLED', $this->asToken($this->ownerToken)->getJson($this->url("/invoices/{$order['invoice']['invoice_id']}/document"))->json('data.html'));
    }

    public function test_the_renderer_loops_hides_and_escapes(): void
    {
        $rendered = app(TemplateHandler::class)->render(
            '{{#items}}[{{name}}]{{/items}}{{^missing}}none{{/missing}}{{#flag}}yes{{/flag}}{{a.b}}',
            ['items' => [['name' => 'x'], ['name' => '<i>']], 'flag' => false, 'a' => ['b' => '"q"']],
        );

        $this->assertSame('[x][&lt;i&gt;]none&quot;q&quot;', $rendered);
        $this->assertSame('Indian Rupees One Lakh Twenty Three Thousand Four Hundred Fifty Six and Fifty Paise Only', app(DocumentService::class)->amountInWords(123456.50));
    }

    /** A confirmed sale of one shirt, cash in full unless the overrides say otherwise. */
    private function sale(array $overrides = []): array
    {
        return $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId,
            'items' => [['product_id' => $this->shirtId, 'quantity' => 2]],
            'confirm' => true,
            'payments' => [['payment_method' => 'cash', 'amount' => 236]],
            ...$overrides,
        ])->assertCreated()->json('data');
    }
}
