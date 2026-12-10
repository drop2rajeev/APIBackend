<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClientIntegration;
use App\Models\Party;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Payment links: owner-only encrypted keys, a link for an order's due, a signed webhook that records the payment exactly once. */
final class PaymentLinkTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private string $ownerToken;

    private int $customerId;

    private array $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
        $this->ownerToken = $this->signIn($this->owner);
        Http::fake([
            'api.razorpay.com/v1/payment_links?*' => Http::response(['items' => []]),
            'api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_Abc123', 'short_url' => 'https://rzp.io/i/abc']),
            'api.razorpay.com/v1/payment_links/*/cancel' => Http::response(['status' => 'cancelled']),
        ]);

        $shirtId = $this->asToken($this->ownerToken)->postJson($this->url('/products'), ['name' => 'Shirt', 'unit' => 'pcs', 'sale_price' => 118, 'tax_rate' => 18])->json('data.product_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/stock/opening'), ['product_id' => $shirtId, 'warehouse_id' => $this->warehouseId, 'quantity' => 5, 'unit_cost' => 60]);
        $this->customerId = $this->asToken($this->ownerToken)->postJson($this->url('/customers'), ['name' => 'Anita', 'phone' => '9876543210'])->json('data.party_id');
        $this->order = $this->asToken($this->ownerToken)->postJson($this->url('/orders'), [
            'warehouse_id' => $this->warehouseId, 'customer_party_id' => $this->customerId, 'items' => [['product_id' => $shirtId, 'quantity' => 1]], 'confirm' => true,
        ])->assertCreated()->json('data');
    }

    public function test_keys_are_owner_only_encrypted_and_never_returned(): void
    {
        $this->asToken($this->signIn($this->neha))->putJson('/api/v1/client/settings/integrations/payment/razorpay', $this->keys())->assertForbidden();

        $saved = $this->asToken($this->ownerToken)->putJson('/api/v1/client/settings/integrations/payment/razorpay', $this->keys())->assertOk();
        $saved->assertJsonPath('data.is_active', true)->assertJsonPath('data.masked.key_secret', 'secr••••1234')->assertJsonPath('data.settings.mode', 'test');
        $this->assertStringNotContainsString('secret-key-1234', $saved->getContent());
        $this->assertStringNotContainsString('secret-key-1234', (string) ClientIntegration::query()->toBase()->value('credentials'));

        // A blank secret keeps the saved one.
        $this->asToken($this->ownerToken)->putJson('/api/v1/client/settings/integrations/payment/razorpay', ['key_id' => 'rzp_test_Key1', 'is_active' => true])->assertOk();
        $this->assertSame('secret-key-1234', ClientIntegration::query()->first()->credentials['key_secret']);
    }

    public function test_a_link_for_the_due_is_paid_once_by_the_signed_webhook(): void
    {
        $this->asToken($this->ownerToken)->postJson($this->url('/payment-links'), ['order_id' => $this->order['order_id']])
            ->assertStatus(422)->assertJsonPath('message', 'Connect your Razorpay account first: Settings → Integrations (owner).');
        $integrationId = $this->asToken($this->ownerToken)->putJson('/api/v1/client/settings/integrations/payment/razorpay', $this->keys())->json('data.client_integration_id');

        $link = $this->asToken($this->ownerToken)->postJson($this->url('/payment-links'), ['order_id' => $this->order['order_id']])->assertCreated();
        $link->assertJsonPath('data.amount', '118.00')->assertJsonPath('data.short_url', 'https://rzp.io/i/abc');
        // The same click again returns the open link, no second one.
        $this->asToken($this->ownerToken)->postJson($this->url('/payment-links'), ['order_id' => $this->order['order_id']])->assertCreated()
            ->assertJsonPath('data.payment_link_id', $link->json('data.payment_link_id'));

        $body = json_encode([
            'event' => 'payment_link.paid',
            'payload' => ['payment_link' => ['entity' => ['id' => 'plink_Abc123', 'amount_paid' => 11800]], 'payment' => ['entity' => ['id' => 'pay_Xyz']]],
        ]);
        $this->call('POST', "/webhooks/razorpay/{$integrationId}", [], [], [], ['HTTP_X-Razorpay-Signature' => 'forged', 'CONTENT_TYPE' => 'application/json'], $body)->assertUnauthorized();

        $signed = ['HTTP_X-Razorpay-Signature' => hash_hmac('sha256', $body, 'hook-secret'), 'CONTENT_TYPE' => 'application/json'];
        $this->call('POST', "/webhooks/razorpay/{$integrationId}", [], [], [], $signed, $body)->assertOk();
        $this->call('POST', "/webhooks/razorpay/{$integrationId}", [], [], [], $signed, $body)->assertOk();

        $this->asToken($this->ownerToken)->getJson($this->url("/orders/{$this->order['order_id']}"))->assertJsonPath('data.payment_status', 'paid');
        $this->asToken($this->ownerToken)->getJson($this->url('/payments?order_id='.$this->order['order_id']))->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payment_method', 'gateway')->assertJsonPath('data.0.transaction_reference', 'pay_Xyz');
        $this->asToken($this->ownerToken)->getJson($this->url('/payment-links'))->assertJsonPath('data.0.status', 'paid');
        $this->assertSame('0.00', Party::query()->whereKey($this->customerId)->value('balance_amount'));
    }

    public function test_an_open_link_can_be_cancelled_and_a_paid_order_gets_no_link(): void
    {
        $this->asToken($this->ownerToken)->putJson('/api/v1/client/settings/integrations/payment/razorpay', $this->keys())->assertOk();
        $linkId = $this->asToken($this->ownerToken)->postJson($this->url('/payment-links'), ['order_id' => $this->order['order_id'], 'amount' => 50])->json('data.payment_link_id');

        $this->asToken($this->ownerToken)->postJson($this->url("/payment-links/{$linkId}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->asToken($this->ownerToken)->postJson($this->url("/payment-links/{$linkId}/cancel"))->assertConflict();

        $this->asToken($this->ownerToken)->postJson($this->url('/payments'), [
            'payment_direction' => 'received', 'reference_type' => 'order', 'reference_id' => $this->order['order_id'], 'amount' => 118, 'payment_method' => 'cash',
        ])->assertCreated();
        $this->asToken($this->ownerToken)->postJson($this->url('/payment-links'), ['order_id' => $this->order['order_id']])->assertJsonValidationErrors('amount');
    }

    private function keys(): array
    {
        return ['key_id' => 'rzp_test_Key1', 'key_secret' => 'secret-key-1234', 'webhook_secret' => 'hook-secret', 'is_active' => true];
    }
}
