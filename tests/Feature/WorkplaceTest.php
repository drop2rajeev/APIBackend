<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Database\Seeders\ApplicationDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Sign-in tied to one workplace (client): choosing, switching, refreshing, and losing access when removed or disabled. */
final class WorkplaceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $neha;

    private int $clientId;

    private int $businessId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();

        $seeder = new ApplicationDataSeeder;
        $seeder->currencies();
        $seeder->countries();
        $seeder->plans();

        $this->owner = User::factory()->create(['name' => 'Rakesh Sharma']);
        $this->neha = User::factory()->create(['email' => 'neha@example.test', 'name' => 'Neha Gupta']);

        $ownerToken = $this->signIn($this->owner)['access_token'];
        $this->businessId = $this->createBusiness($ownerToken, 'Sharma Medicals');
        $this->clientId = (int) PersonalAccessToken::query()->whereNotNull('bound_client_id')->value('bound_client_id');

        $this->asToken($ownerToken)->postJson("/api/v1/client/businesses/{$this->businessId}/trial")->assertOk();
        $this->asToken($ownerToken)->postJson("/api/v1/client/businesses/{$this->businessId}/employees", [
            'email' => 'neha@example.test',
            'role' => 'employee',
            'department_id' => Department::query()->where('name', 'Sales counter')->value('department_id'),
        ])->assertCreated();

        $employeeId = Employee::query()->value('employee_id');
        $nehaToken = $this->signIn($this->neha)['access_token'];
        $this->asToken($nehaToken)->postJson("/api/v1/client/invites/{$employeeId}/accept")->assertOk();
    }

    public function test_the_first_business_ties_the_sign_in_to_the_new_account(): void
    {
        $session = $this->signIn($this->owner);

        $this->assertSame($this->clientId, $session['client_id']);
        $this->asToken($session['access_token'])
            ->getJson('/api/v1/client/my-access')
            ->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.businesses.0.name', 'Sharma Medicals');
    }

    public function test_one_workplace_opens_at_sign_in_and_staff_see_only_their_access(): void
    {
        $session = $this->signIn($this->neha);
        $this->assertSame($this->clientId, $session['client_id']);

        $token = $session['access_token'];
        $this->asToken($token)
            ->getJson('/api/v1/client/my-access')
            ->assertOk()
            ->assertJsonPath('data.role', 'employee')
            ->assertJsonPath('data.businesses.0.department_name', 'Sales counter')
            ->assertJsonPath('data.businesses.0.areas.sales', 'edit')
            ->assertJsonPath('data.businesses.0.money', false);

        // Owner pages and the owner's onboarding stay closed to staff.
        $this->asToken($token)->getJson('/api/v1/client/departments')->assertForbidden();
        $this->asToken($token)->getJson("/api/v1/client/businesses/{$this->businessId}/employees")->assertForbidden();
        $this->asToken($token)->getJson('/api/v1/client/businesses')->assertForbidden();
    }

    public function test_several_workplaces_are_chosen_and_switched_without_a_password(): void
    {
        // Neha opens her own shop too: now she has two workplaces.
        $nehaToken = $this->signIn($this->neha)['access_token'];
        $setupToken = $this->asToken($nehaToken)
            ->postJson('/api/v1/auth/workplace', ['client_id' => null])
            ->assertOk()
            ->json('data.access_token');
        $this->createBusiness($setupToken, 'Neha Fashions');

        $session = $this->signIn($this->neha);
        $this->assertNull($session['client_id']);
        $this->asToken($session['access_token'])->getJson('/api/v1/client/my-access')->assertForbidden();

        $workplaces = $this->asToken($session['access_token'])->getJson('/api/v1/auth/workplaces')->assertOk()->json('data');
        $this->assertCount(2, $workplaces);
        $employer = collect($workplaces)->firstWhere('client_id', $this->clientId);
        $this->assertSame('Rakesh Sharma', $employer['owner_name']);
        $this->assertFalse($employer['is_owner']);
        $this->assertSame([['business_id' => $this->businessId, 'name' => 'Sharma Medicals', 'role' => 'employee', 'department_name' => 'Sales counter']], $employer['businesses']);

        $switched = $this->asToken($session['access_token'])
            ->postJson('/api/v1/auth/workplace', ['client_id' => $this->clientId])
            ->assertOk()
            ->assertJsonPath('data.client_id', $this->clientId)
            ->json('data');

        // The old pair is gone; the new one works in the chosen account only.
        $this->asToken($session['access_token'])->getJson('/api/v1/auth/my-profile')->assertUnauthorized();
        $this->asToken($switched['access_token'])->getJson('/api/v1/client/my-access')->assertOk()->assertJsonPath('data.role', 'employee');

        // A refresh keeps the workplace.
        $refreshed = $this->asToken($switched['refresh_token'])->postJson('/api/v1/auth/refresh')->assertOk()->json('data');
        $this->assertSame($this->clientId, $refreshed['client_id']);
    }

    public function test_nobody_switches_into_an_account_they_do_not_work_in(): void
    {
        $stranger = User::factory()->create();
        $token = $this->signIn($stranger)['access_token'];

        $this->asToken($token)
            ->postJson('/api/v1/auth/workplace', ['client_id' => $this->clientId])
            ->assertForbidden();
        $this->asToken($token)->getJson('/api/v1/auth/workplaces')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_removed_or_disabled_staff_are_signed_out_of_that_account_at_once(): void
    {
        $ownerToken = $this->signIn($this->owner)['access_token'];
        $employeeId = Employee::query()->value('employee_id');
        $staffUrl = "/api/v1/client/businesses/{$this->businessId}/employees/{$employeeId}";

        $nehaToken = $this->signIn($this->neha)['access_token'];
        $this->asToken($ownerToken)->patchJson("{$staffUrl}/status", ['status' => 'disabled'])->assertOk();
        $this->asToken($nehaToken)->getJson('/api/v1/client/my-access')->assertUnauthorized();
        $this->assertSame(0, $this->tokensOf($this->neha));

        $this->asToken($ownerToken)->patchJson("{$staffUrl}/status", ['status' => 'active'])->assertOk();
        $nehaToken = $this->signIn($this->neha)['access_token'];
        $this->asToken($ownerToken)->deleteJson($staffUrl)->assertOk();
        $this->asToken($nehaToken)->getJson('/api/v1/client/my-access')->assertUnauthorized();
        $this->assertSame(0, $this->tokensOf($this->neha));
    }

    public function test_the_workplace_check_reads_no_table_once_the_access_map_is_cached(): void
    {
        $token = $this->signIn($this->neha)['access_token'];
        $this->asToken($token)->getJson('/api/v1/client/my-access')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->asToken($token)->getJson('/api/v1/client/my-access')->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        // Token + user (Sanctum), then the page's own two reads (businesses, staff rows with department names); none for the workplace check.
        $this->assertCount(4, $queries, $queries->implode("\n"));
    }

    public function test_an_employee_without_the_staff_or_settings_area_reaches_neither(): void
    {
        $token = $this->signIn($this->neha)['access_token'];

        $this->asToken($token)->getJson($this->staffUrl())->assertForbidden();
        $this->asToken($token)->getJson('/api/v1/client/departments')->assertForbidden();
        $this->asToken($token)->getJson("/api/v1/client/businesses/{$this->businessId}")->assertForbidden();

        // Their own profile is theirs whatever their access.
        $this->asToken($token)->getJson('/api/v1/client/settings')->assertOk()->assertJsonPath('data.company.is_owner', false);
        $this->asToken($token)->putJson('/api/v1/client/settings/profile', ['name' => 'Neha G'])->assertOk();
        $this->asToken($token)->putJson('/api/v1/client/settings/company', ['fy_start_month' => 1])->assertForbidden();
    }

    public function test_a_staff_manager_gives_only_the_access_they_hold(): void
    {
        // The owner lets Neha manage staff and read the business profile, on top of the Sales counter.
        $this->updateNeha(['areas' => ['staff' => 'edit', 'settings' => 'view']]);
        $token = $this->signIn($this->neha)['access_token'];

        $this->asToken($token)->getJson($this->staffUrl())->assertOk();
        $this->asToken($token)->getJson('/api/v1/client/departments')->assertOk();
        $this->asToken($token)->getJson("/api/v1/client/businesses/{$this->businessId}")->assertOk();
        $this->asToken($token)
            ->putJson("/api/v1/client/businesses/{$this->businessId}", ['name' => 'Taken', 'business_type' => 'general'])
            ->assertForbidden();

        // Sales counter is within her access; Management (approve on sales) and money are not; partners are the owner's.
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('ravi@example.test', 'Sales counter'))->assertCreated();
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('amit@example.test', 'Management'))->assertForbidden();
        $this->asToken($token)
            ->postJson($this->staffUrl(), $this->invite('amit@example.test', 'Sales counter', ['money' => true]))
            ->assertForbidden();
        $this->asToken($token)
            ->postJson($this->staffUrl(), ['email' => 'amit@example.test', 'role' => 'partner'])
            ->assertForbidden();

        // Never her own row, never a removal, never the departments or the plan.
        $ownRow = Employee::query()->where('user_id', $this->neha->user_id)->value('employee_id');
        $this->asToken($token)->patchJson($this->staffUrl("/{$ownRow}/status"), ['status' => 'disabled'])->assertForbidden();
        $raviRow = Employee::query()->where('email', 'ravi@example.test')->value('employee_id');
        $this->asToken($token)->deleteJson($this->staffUrl("/{$raviRow}"))->assertForbidden();
        $this->asToken($token)->postJson('/api/v1/client/departments', ['name' => 'Delivery', 'permissions' => ['areas' => []]])->assertForbidden();
        $this->asToken($token)->postJson("/api/v1/client/businesses/{$this->businessId}/trial")->assertForbidden();
    }

    public function test_a_partner_runs_the_business_but_not_billing_partners_departments_or_removals(): void
    {
        $vikram = User::factory()->create(['email' => 'vikram@example.test']);
        $this->asToken($this->ownerToken())
            ->postJson($this->staffUrl(), ['email' => 'vikram@example.test', 'role' => 'partner'])
            ->assertCreated();
        $inviteId = Employee::query()->where('email', 'vikram@example.test')->value('employee_id');
        $this->asToken($this->signIn($vikram)['access_token'])->postJson("/api/v1/client/invites/{$inviteId}/accept")->assertOk();

        $token = $this->signIn($vikram)['access_token'];
        $this->asToken($token)->getJson('/api/v1/client/my-access')->assertOk()->assertJsonPath('data.role', 'partner');
        // The list names the real owner, never the person looking at it.
        $this->asToken($token)->getJson($this->staffUrl())->assertOk()->assertJsonPath('data.owner.name', 'Rakesh Sharma');
        $this->asToken($token)
            ->putJson("/api/v1/client/businesses/{$this->businessId}", ['name' => 'Sharma Medical Store', 'business_type' => 'general'])
            ->assertOk();
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('amit@example.test', 'Management'))->assertCreated();

        $this->asToken($token)->postJson($this->staffUrl(), ['email' => 'kiran@example.test', 'role' => 'partner'])->assertForbidden();
        $this->asToken($token)->deleteJson($this->staffUrl('/'.$inviteId))->assertForbidden();
        $this->asToken($token)->postJson('/api/v1/client/departments', ['name' => 'Delivery', 'permissions' => ['areas' => []]])->assertForbidden();
        $this->asToken($token)->postJson("/api/v1/client/businesses/{$this->businessId}/trial")->assertForbidden();
    }

    public function test_the_staff_list_costs_the_same_queries_whatever_the_head_count(): void
    {
        $token = $this->ownerToken();
        $countQueries = function () use ($token): int {
            $this->asToken($token)->getJson($this->staffUrl())->assertOk();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->asToken($token)->getJson($this->staffUrl())->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $withOne = $countQueries();
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('ravi@example.test', 'Sales counter'))->assertCreated();
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('amit@example.test', 'Warehouse'))->assertCreated();

        // Token + user, then business, staff, their accounts, departments, owner, seat count, plan.
        $this->assertSame($withOne, $countQueries());
        $this->assertSame(9, $withOne);
    }

    public function test_every_change_writes_one_row_in_its_module_log_and_the_owner_reads_each_history(): void
    {
        $token = $this->ownerToken();
        $businessHistory = "/api/v1/client/businesses/{$this->businessId}/history";

        $this->asToken($token)
            ->putJson("/api/v1/client/businesses/{$this->businessId}", ['name' => 'Sharma Medical Store', 'business_type' => 'general'])
            ->assertOk();
        $this->asToken($token)->putJson('/api/v1/client/settings/company', ['fy_start_month' => 1])->assertOk();
        $this->asToken($token)
            ->postJson('/api/v1/client/departments', ['name' => 'Delivery', 'permissions' => ['areas' => ['sales' => 'view'], 'money' => false]])
            ->assertCreated();

        $business = $this->asToken($token)->getJson($businessHistory)->assertOk();
        $this->assertSame(['updated', 'trial_started', 'created'], array_column($business->json('data'), 'action'));
        // MySQL JSON reorders keys, so the pair is compared without order.
        $this->assertEquals(['old' => 'Sharma Medicals', 'new' => 'Sharma Medical Store'], $business->json('data.0.changed_values.name'));
        $this->assertSame('Rakesh Sharma', $business->json('data.0.user.name'));

        $this->asToken($token)->getJson($this->staffUrl('/history'))->assertOk()
            ->assertJsonPath('data.0.action', 'invited')
            ->assertJsonPath('data.0.changed_values.email', 'neha@example.test');
        $company = $this->asToken($token)->getJson('/api/v1/client/settings/company/history')->assertOk();
        $this->assertEquals(['old' => 4, 'new' => 1], $company->json('data.0.changed_values.fy_start_month'));
        $this->asToken($token)->getJson('/api/v1/client/departments/history')->assertOk()
            ->assertJsonPath('data.0.action', 'created')
            ->assertJsonPath('data.0.changed_values.name', 'Delivery');

        // A save that changes nothing writes nothing.
        $this->asToken($token)
            ->putJson("/api/v1/client/businesses/{$this->businessId}", ['name' => 'Sharma Medical Store', 'business_type' => 'general'])
            ->assertOk();
        $this->assertCount(3, $this->asToken($token)->getJson($businessHistory)->json('data'));
    }

    public function test_a_partner_reads_history_without_billing_and_an_employee_reads_none(): void
    {
        $vikram = User::factory()->create(['email' => 'vikram@example.test']);
        $this->asToken($this->ownerToken())
            ->postJson($this->staffUrl(), ['email' => 'vikram@example.test', 'role' => 'partner'])
            ->assertCreated();
        $inviteId = Employee::query()->where('email', 'vikram@example.test')->value('employee_id');
        $this->asToken($this->signIn($vikram)['access_token'])->postJson("/api/v1/client/invites/{$inviteId}/accept")->assertOk();

        $history = $this->asToken($this->signIn($vikram)['access_token'])
            ->getJson("/api/v1/client/businesses/{$this->businessId}/history")
            ->assertOk();
        $this->assertSame(['created'], array_column($history->json('data'), 'action'));
        $this->assertNotContains('trial_started', array_column($history->json('meta.actions'), 'value'));

        $nehaToken = $this->signIn($this->neha)['access_token'];
        $this->asToken($nehaToken)->getJson("/api/v1/client/businesses/{$this->businessId}/history")->assertForbidden();
        $this->asToken($nehaToken)->getJson('/api/v1/client/departments/history')->assertForbidden();
    }

    public function test_a_history_page_costs_the_same_queries_whatever_its_length(): void
    {
        $token = $this->ownerToken();
        $countQueries = function () use ($token): int {
            $this->asToken($token)->getJson($this->staffUrl('/history'))->assertOk();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->asToken($token)->getJson($this->staffUrl('/history'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $withOne = $countQueries();
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('ravi@example.test', 'Sales counter'))->assertCreated();
        $this->asToken($token)->postJson($this->staffUrl(), $this->invite('amit@example.test', 'Warehouse'))->assertCreated();

        // Token + user, then the page and the people on it.
        $this->assertSame($withOne, $countQueries());
        $this->assertSame(4, $withOne);
    }

    public function test_products_edit_manages_categories_and_products_view_only_reads_them(): void
    {
        $token = $this->ownerToken();
        $url = "/api/v1/client/businesses/{$this->businessId}/categories";

        $this->asToken($token)->postJson($url, ['name' => '  Surgical   items '])
            ->assertCreated()
            ->assertJsonPath('data.0.name', 'Surgical items');
        $this->asToken($token)->postJson($url, ['name' => 'Medicines'])->assertCreated()->assertJsonCount(2, 'data');
        $this->asToken($token)->postJson($url, ['name' => 'medicines'])->assertUnprocessable()->assertJsonValidationErrors('name');

        $categoryId = $this->asToken($token)->getJson($url)->assertOk()->json('data.0.category_id');
        $this->asToken($token)->patchJson("{$url}/{$categoryId}", ['name' => 'Medicines & OTC'])
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Medicines & OTC');

        // Sales counter holds Products = view: reads the list, changes nothing.
        $nehaToken = $this->signIn($this->neha)['access_token'];
        $this->asToken($nehaToken)->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->asToken($nehaToken)->postJson($url, ['name' => 'Tea'])->assertForbidden();
        $this->asToken($nehaToken)->deleteJson("{$url}/{$categoryId}")->assertForbidden();

        // A category of another business answers 404, like a missing one.
        $otherBusinessId = $this->createBusiness($token, 'Sharma Electricals');
        $this->asToken($token)->deleteJson("/api/v1/client/businesses/{$otherBusinessId}/categories/{$categoryId}")->assertNotFound();

        $this->asToken($token)->deleteJson("{$url}/{$categoryId}")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_category_list_costs_the_same_queries_whatever_its_length(): void
    {
        $token = $this->ownerToken();
        $url = "/api/v1/client/businesses/{$this->businessId}/categories";
        $countQueries = function () use ($token, $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->asToken($token)->getJson($url)->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->asToken($token)->postJson($url, ['name' => 'Medicines'])->assertCreated();
        $withOne = $countQueries();
        $this->asToken($token)->postJson($url, ['name' => 'Surgical'])->assertCreated();
        $this->asToken($token)->postJson($url, ['name' => 'Tea'])->assertCreated();

        // Token + user, then the categories.
        $this->assertSame($withOne, $countQueries());
        $this->assertSame(3, $withOne);
    }

    private function updateNeha(array $personal): void
    {
        $employeeId = Employee::query()->where('user_id', $this->neha->user_id)->value('employee_id');

        $this->asToken($this->ownerToken())->putJson($this->staffUrl("/{$employeeId}"), [
            'role' => 'employee',
            'department_id' => $this->departmentId('Sales counter'),
            'permissions' => $personal,
        ])->assertOk();
    }

    private function invite(string $email, string $department, array $personal = []): array
    {
        return [
            'email' => $email,
            'role' => 'employee',
            'department_id' => $this->departmentId($department),
            'permissions' => $personal,
        ];
    }

    private function departmentId(string $name): int
    {
        return Department::query()->where('client_id', $this->clientId)->where('name', $name)->value('department_id');
    }

    private function staffUrl(string $path = ''): string
    {
        return "/api/v1/client/businesses/{$this->businessId}/employees{$path}";
    }

    private function ownerToken(): string
    {
        return $this->signIn($this->owner)['access_token'];
    }

    private function signIn(User $user): array
    {
        return $this->resetAuth()
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->json('data');
    }

    private function createBusiness(string $token, string $name): int
    {
        return $this->asToken($token)->postJson('/api/v1/client/businesses', [
            'name' => $name,
            'business_type' => 'general',
            'billing_address_line1' => '12 MG Road',
            'billing_city' => 'Pune',
            'billing_country_id' => Country::cached()->firstWhere('country_code', 'IN')->country_id,
            'is_delivery_same_as_billing' => true,
        ])->assertCreated()->json('data.business_id');
    }

    /** Sign-ins of the user tied to the shop's account; one not tied to it never reached it. */
    private function tokensOf(User $user): int
    {
        return PersonalAccessToken::query()
            ->where('tokenable_id', $user->user_id)
            ->where('bound_client_id', $this->clientId)
            ->count();
    }

    private function asToken(string $token): static
    {
        return $this->resetAuth()->withToken($token);
    }

    private function resetAuth(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this;
    }
}
