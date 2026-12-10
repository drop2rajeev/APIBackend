<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Party;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Customers, referrers and vendors of a business: one parties table, each page its own role and area, a vendor's dues only with money access. */
final class PartyTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
    }

    public function test_a_customer_is_saved_with_its_first_address_as_default_and_found_by_name_or_phone(): void
    {
        $token = $this->signIn($this->neha);

        $customer = $this->asToken($token)->postJson($this->url('/customers'), [
            'name' => 'Anita Desai',
            'phone' => '98765 43210',
            'email' => 'Anita@Example.TEST',
            'address' => ['address_line1' => '4 Park Street', 'city' => 'Pune', 'state_code' => '27'],
        ])->assertCreated();
        $customer->assertJsonPath('data.phone', '9876543210')
            ->assertJsonPath('data.email', 'anita@example.test')
            ->assertJsonPath('data.is_customer', true)
            ->assertJsonPath('data.balance_amount', '0.00')
            ->assertJsonPath('data.addresses.0.is_default', true);
        $customerId = $customer->json('data.party_id');

        // A second default takes the flag; deleting it hands the flag back.
        $second = $this->asToken($token)->postJson($this->url("/customers/{$customerId}/addresses"), [
            'label' => 'Clinic', 'address_line1' => '9 FC Road', 'city' => 'Pune', 'is_default' => true,
        ])->assertCreated();
        $second->assertJsonPath('data.addresses.0.label', 'Clinic')->assertJsonPath('data.addresses.1.is_default', false);
        $clinicId = $second->json('data.addresses.0.party_address_id');
        $this->asToken($token)->deleteJson($this->url("/customers/{$customerId}/addresses/{$clinicId}"))
            ->assertOk()
            ->assertJsonCount(1, 'data.addresses')
            ->assertJsonPath('data.addresses.0.is_default', true);

        $this->asToken($token)->getJson($this->url('/customers?q=anita'))->assertOk()->assertJsonCount(1, 'data');
        $this->asToken($token)->getJson($this->url('/customers?q=98765'))->assertOk()->assertJsonCount(1, 'data');
        $this->asToken($token)->getJson($this->url('/customers?q=12345'))->assertOk()->assertJsonCount(0, 'data');

        // The same number twice is refused, naming who holds it.
        $this->asToken($token)->postJson($this->url('/customers'), ['name' => 'Someone', 'phone' => '9876543210'])
            ->assertJsonValidationErrors('phone');
    }

    public function test_vendors_have_their_own_area_and_their_dues_are_money_data(): void
    {
        $ownerToken = $this->signIn($this->owner);
        $vendorId = $this->asToken($ownerToken)->postJson($this->url('/vendors'), [
            'name' => 'Cipla Distributors',
            'gstin' => '27abcde1234f1z5',
        ])->assertCreated()->assertJsonPath('data.is_supplier', true)->assertJsonPath('data.gstin', '27ABCDE1234F1Z5')->json('data.party_id');

        $this->assertArrayHasKey('balance_amount', $this->asToken($ownerToken)->getJson($this->url("/vendors/{$vendorId}"))->json('data'));

        // A vendor is not a customer: the customers page answers 404 for it.
        $this->asToken($ownerToken)->getJson($this->url("/customers/{$vendorId}"))->assertNotFound();

        // Sales counter has no Vendors area at all.
        $nehaToken = $this->signIn($this->neha);
        $this->asToken($nehaToken)->getJson($this->url('/vendors'))->assertForbidden();

        // Marking the vendor as a customer too puts it on the customers page, where its dues are not money data.
        $this->asToken($ownerToken)->putJson($this->url("/vendors/{$vendorId}"), [
            'name' => 'Cipla Distributors', 'is_customer' => true, 'is_supplier' => true, 'is_referrer' => false,
        ])->assertOk();
        $row = $this->asToken($nehaToken)->getJson($this->url('/customers'))->assertOk()->json('data.0');
        $this->assertArrayHasKey('balance_amount', $row);

        $this->asToken($ownerToken)->putJson($this->url("/vendors/{$vendorId}"), [
            'name' => 'Cipla Distributors', 'is_customer' => false, 'is_supplier' => false, 'is_referrer' => false,
        ])->assertJsonValidationErrors('is_customer');
    }

    public function test_deleting_needs_approve_and_settled_dues_and_frees_the_phone(): void
    {
        $nehaToken = $this->signIn($this->neha);
        $customerId = $this->asToken($nehaToken)->postJson($this->url('/customers'), ['name' => 'Ravi', 'phone' => '9000000001'])->json('data.party_id');

        // Sales counter edits customers but cannot delete them.
        $this->asToken($nehaToken)->deleteJson($this->url("/customers/{$customerId}"))->assertForbidden();

        $ownerToken = $this->signIn($this->owner);
        Party::query()->whereKey($customerId)->update(['balance_amount' => 150]);
        $this->asToken($ownerToken)->deleteJson($this->url("/customers/{$customerId}"))->assertConflict();

        Party::query()->whereKey($customerId)->update(['balance_amount' => 0]);
        $this->asToken($ownerToken)->deleteJson($this->url("/customers/{$customerId}"))->assertOk();
        $this->asToken($nehaToken)->postJson($this->url('/customers'), ['name' => 'Ravi again', 'phone' => '9000000001'])->assertCreated();

        $this->asToken($ownerToken)->getJson($this->url("/customers/{$customerId}/history"))->assertOk()->assertJsonPath('data.0.action', 'deleted');
    }

    public function test_the_customer_list_costs_the_same_queries_whatever_its_length(): void
    {
        $token = $this->signIn($this->owner);
        $this->asToken($token)->postJson($this->url('/customers'), ['name' => 'Anita'])->assertCreated();
        $withOne = $this->queriesOf($token, '/customers');

        $this->asToken($token)->postJson($this->url('/customers'), ['name' => 'Bharat'])->assertCreated();
        $this->asToken($token)->postJson($this->url('/customers'), ['name' => 'Chetan', 'is_referrer' => true])->assertCreated();

        // Token + user, then the parties.
        $this->assertSame($withOne, $this->queriesOf($token, '/customers'));
        $this->assertSame(3, $withOne);
    }
}
