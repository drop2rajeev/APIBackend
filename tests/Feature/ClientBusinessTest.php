<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Client;
use App\Models\Country;
use App\Models\Department;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\ApplicationDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Client → onboarding, businesses, address, logo, the one free trial and settings; an owner reaches only their own rows. */
final class ClientBusinessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->freezeTime();
        $seeder = new ApplicationDataSeeder;
        $seeder->currencies();
        $seeder->countries();
        $seeder->plans();
        $this->owner = User::factory()->create(['phone' => '+919800000001']);
        $this->token = $this->signIn($this->owner);
    }

    public function test_onboarding_creates_the_account_business_address_and_main_warehouse_then_the_trial(): void
    {
        $this->asOwner()->getJson('/api/v1/client/onboarding')->assertOk()->assertJsonPath('data.next_step', 'business')->assertJsonPath('data.trial_days', 30);

        $business = $this->asOwner()->postJson('/api/v1/client/businesses', $this->businessPayload())->assertCreated()
            ->assertJsonPath('data.email', $this->owner->email)
            ->assertJsonPath('data.phone', '+919800000001')
            ->assertJsonPath('data.warehouse_count', 1)
            ->assertJsonPath('data.subscription.status', 'awaiting_plan')
            ->assertJsonPath('data.address.billing.email', $this->owner->email)
            ->assertJsonPath('data.address.billing.state_name', 'Maharashtra')
            ->assertJsonPath('data.address.billing.country_name', 'India')
            ->assertJsonPath('data.address.delivery.city', 'Pune')
            ->json('data');

        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{10}$/', $business['business_code']);
        $client = Client::query()->sole();
        $this->assertSame('INR', $client->meta['currency']['currency_code']);
        $this->assertSame($this->owner->user_id, $client->created_by);
        $this->asOwner()->getJson('/api/v1/client/onboarding')->assertJsonPath('data.next_step', 'plan')->assertJsonPath('data.plan_business_id', $business['business_id']);

        $this->asOwner()->postJson("/api/v1/client/businesses/{$business['business_id']}/trial")->assertOk()
            ->assertJsonPath('data.subscription.status', 'trial')->assertJsonPath('data.subscription.days_left', 30);
        $this->assertSame('Free trial', Subscription::query()->sole()->meta['plan']['plan_name']);
        $this->asOwner()->getJson('/api/v1/client/onboarding')->assertJsonPath('data.next_step', 'ready')->assertJsonPath('data.trial_days', null);
    }

    public function test_the_first_business_seeds_the_four_departments_once(): void
    {
        $this->createBusiness();
        $this->createBusiness();

        $departments = Department::query()->get()->keyBy('name');
        $this->assertSame(array_keys(Department::DEFAULTS), $departments->keys()->all());
        $this->assertTrue($departments->every(fn (Department $department): bool => $department->is_system && $department->created_by === $this->owner->user_id));
        $this->assertEquals(['areas' => ['sales' => 'none', 'orders' => 'view', 'customers' => 'view', 'products' => 'view', 'stock' => 'view', 'purchases' => 'approve', 'vendors' => 'edit', 'payments' => 'approve', 'expenses' => 'approve', 'reports' => 'view', 'staff' => 'none', 'settings' => 'none'], 'money' => true], $departments['Accounts']->permissions);
        $this->assertFalse($departments['Sales counter']->permissions['money']);
    }

    public function test_the_trial_is_given_once_per_account_follows_the_admin_days_and_can_be_switched_off(): void
    {
        Plan::query()->where('is_trial', true)->first()->update(['duration_count' => 7]);
        $first = $this->createBusiness();
        $second = $this->createBusiness();

        $this->asOwner()->postJson("/api/v1/client/businesses/{$first}/trial")->assertOk()->assertJsonPath('data.subscription.days_left', 7);
        $this->asOwner()->postJson("/api/v1/client/businesses/{$first}/trial")->assertStatus(422);
        $this->asOwner()->postJson("/api/v1/client/businesses/{$second}/trial")->assertStatus(422);
        $this->assertSame(1, Subscription::query()->count());

        $other = User::factory()->create();
        $otherToken = $this->signIn($other);
        Plan::query()->where('is_trial', true)->first()->update(['is_active' => false]);
        $otherBusiness = $this->resetAuth()->withToken($otherToken)->postJson('/api/v1/client/businesses', $this->businessPayload())->json('data.business_id');
        $this->resetAuth()->withToken($otherToken)->postJson("/api/v1/client/businesses/{$otherBusiness}/trial")
            ->assertStatus(422)->assertJsonPath('message', 'The free trial is not available right now. Please choose a plan.');
    }

    public function test_the_conditional_update_refuses_a_second_trial_even_when_the_first_check_passed(): void
    {
        $businessId = $this->createBusiness();
        Client::query()->update(['trial_used' => true]);
        Cache::flush();

        // The service read "trial available" before; the claim on clients.trial_used still says no.
        $this->asOwner()->postJson("/api/v1/client/businesses/{$businessId}/trial")->assertStatus(422);
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_an_owner_never_reaches_another_owners_business(): void
    {
        $other = User::factory()->create();
        $otherToken = $this->signIn($other);
        $otherBusiness = $this->resetAuth()->withToken($otherToken)->postJson('/api/v1/client/businesses', $this->businessPayload())->json('data.business_id');

        // No account yet: owner pages ask to choose a workplace first.
        $this->asOwner()->getJson("/api/v1/client/businesses/{$otherBusiness}")->assertForbidden();

        // With an account of its own, another owner's business is simply not found.
        $this->createBusiness();
        $this->asOwner()->getJson("/api/v1/client/businesses/{$otherBusiness}")->assertNotFound();
        $this->asOwner()->putJson("/api/v1/client/businesses/{$otherBusiness}", ['name' => 'Taken', 'business_type' => 'general'])->assertNotFound();
        $this->asOwner()->postJson("/api/v1/client/businesses/{$otherBusiness}/trial")->assertNotFound();
        $this->asOwner()->getJson('/api/v1/client/businesses')->assertOk()->assertJsonCount(1, 'data');
        $this->resetAuth()->getJson('/api/v1/client/businesses')->assertUnauthorized();
    }

    public function test_business_and_address_edits_with_delivery_rules_from_the_backend(): void
    {
        $businessId = $this->createBusiness();
        $code = Business::query()->value('business_code');

        $this->asOwner()->putJson("/api/v1/client/businesses/{$businessId}", ['name' => 'New name', 'business_type' => 'pharmacy', 'gstin' => '27abcde1234f1z5', 'business_code' => 'HACKED1234'])
            ->assertOk()->assertJsonPath('data.name', 'New name')->assertJsonPath('data.gstin', '27ABCDE1234F1Z5')->assertJsonPath('data.business_code', $code);
        $this->asOwner()->putJson("/api/v1/client/businesses/{$businessId}", ['name' => 'X', 'business_type' => 'spaceship'])->assertStatus(422);

        $this->asOwner()->putJson("/api/v1/client/businesses/{$businessId}/address", [...$this->addressPayload(), 'is_delivery_same_as_billing' => false])
            ->assertStatus(422)->assertJsonPath('message', 'Enter the delivery address, or tick "Delivery address same as billing".');
        $this->asOwner()->putJson("/api/v1/client/businesses/{$businessId}/address", [...$this->addressPayload(), 'is_delivery_same_as_billing' => false,
            'delivery_address_line1' => 'Godown 4', 'delivery_city' => 'Nashik', 'delivery_country_id' => $this->indiaId(), 'delivery_phone' => '+919811111111'])
            ->assertOk()->assertJsonPath('data.address.delivery.city', 'Nashik')->assertJsonPath('data.address.delivery.country_name', 'India')->assertJsonPath('data.address.billing.city', 'Pune');
    }

    public function test_the_logo_is_stored_as_a_small_webp_and_the_old_one_removed(): void
    {
        Storage::fake('public');
        $businessId = $this->createBusiness();

        $first = $this->asOwner()->post("/api/v1/client/businesses/{$businessId}/logo", ['logo' => UploadedFile::fake()->image('logo.png', 800, 400)], ['Accept' => 'application/json'])->assertOk()->json('data.logo_url');
        $firstPath = Business::query()->value('logo_path');
        $this->assertStringEndsWith('.webp', $firstPath);
        [$width, $height] = getimagesizefromstring(Storage::disk('public')->get($firstPath));
        $this->assertSame([256, 128], [$width, $height]);
        $this->assertNotNull($first);

        $this->asOwner()->post("/api/v1/client/businesses/{$businessId}/logo", ['logo' => UploadedFile::fake()->image('logo.jpg', 100, 100)], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse(Storage::disk('public')->exists($firstPath));
        $this->asOwner()->post("/api/v1/client/businesses/{$businessId}/logo", ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_the_business_list_costs_two_queries_whatever_the_count(): void
    {
        for ($businessNumber = 1; $businessNumber <= 4; $businessNumber++) {
            $this->createBusiness();
        }

        // The first read builds the cached access map the workplace check uses; the list itself is what is measured.
        $this->asOwner()->getJson('/api/v1/client/businesses')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->asOwner()->getJson('/api/v1/client/businesses')->assertOk()->assertJsonCount(4, 'data');
        // Sanctum's token + user lookups are the sign-in's cost, not the list's.
        $appQueries = collect(DB::getQueryLog())->pluck('query')->reject(fn (string $sql): bool => str_contains($sql, 'personal_access_tokens') || str_starts_with($sql, 'select * from `users`'));
        DB::disableQueryLog();

        $this->assertCount(2, $appQueries, $appQueries->implode("\n"));
    }

    public function test_settings_profile_and_company(): void
    {
        User::factory()->create(['phone' => '+919822222222']);
        // Settings belong to an account: none yet = choose or create a workplace first.
        $this->asOwner()->getJson('/api/v1/client/settings')->assertForbidden();
        $this->createBusiness();

        $this->asOwner()->putJson('/api/v1/client/settings/profile', ['name' => 'Owner', 'phone' => '+919822222222'])->assertStatus(422)->assertJsonPath('message', 'This mobile number is already in use.');
        $this->asOwner()->putJson('/api/v1/client/settings/profile', ['name' => 'Owner', 'phone' => '+919833333333'])->assertOk()->assertJsonPath('data.profile.phone', '+919833333333');

        $this->createBusiness();
        $this->asOwner()->putJson('/api/v1/client/settings/company', ['fy_start_month' => 1])->assertOk()
            ->assertJsonPath('data.company.fy_start_month', 1)->assertJsonPath('data.company.currency.symbol', '₹');
        $this->asOwner()->putJson('/api/v1/client/settings/company', ['fy_start_month' => 13])->assertStatus(422);
    }

    private function createBusiness(): int
    {
        return $this->asOwner()->postJson('/api/v1/client/businesses', $this->businessPayload())->assertCreated()->json('data.business_id');
    }

    private function businessPayload(): array
    {
        return ['name' => 'Gupta Traders', 'business_type' => 'general', ...$this->addressPayload()];
    }

    private function addressPayload(): array
    {
        return ['billing_address_line1' => '12 MG Road', 'billing_city' => 'Pune', 'billing_state_code' => '27', 'billing_pincode' => '411001', 'billing_country_id' => $this->indiaId(), 'is_delivery_same_as_billing' => true];
    }

    /** A rolled-back test does not reset auto-increment, so the seeded id is read, never assumed. */
    private function indiaId(): int
    {
        return Country::cached()->firstWhere('country_code', 'IN')->country_id;
    }

    private function signIn(User $user): string
    {
        return $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.access_token');
    }

    private function asOwner(): static
    {
        return $this->resetAuth()->withToken($this->token);
    }

    private function resetAuth(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this;
    }
}
