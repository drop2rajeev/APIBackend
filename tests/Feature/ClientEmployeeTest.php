<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\PermissionHandler;
use App\Models\Client;
use App\Models\Country;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Database\Seeders\ApplicationDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Client → departments and staff: invite, resend, accept, change, disable / enable, remove / restore, and the access map they feed. */
final class ClientEmployeeTest extends TestCase
{
    use RefreshDatabase;

    private const DEPARTMENTS_URL = '/api/v1/client/departments';

    private User $owner;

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

        $this->owner = User::factory()->create();

        $this->businessId = $this->as($this->owner)
            ->postJson('/api/v1/client/businesses', [
                'name' => 'Gupta Traders',
                'business_type' => 'general',
                'billing_address_line1' => '12 MG Road',
                'billing_city' => 'Pune',
                'billing_country_id' => Country::cached()->firstWhere('country_code', 'IN')->country_id,
                'is_delivery_same_as_billing' => true,
            ])
            ->assertCreated()
            ->json('data.business_id');
    }

    public function test_departments_are_added_edited_and_only_custom_empty_ones_deleted_then_restored(): void
    {
        $list = $this->as($this->owner)
            ->getJson(self::DEPARTMENTS_URL)
            ->assertOk()
            ->assertJsonCount(12, 'data.areas')
            ->json('data.departments');
        $this->assertSame(['Management', 'Accounts', 'Sales counter', 'Warehouse'], array_column($list, 'name'));

        $areas = ['sales' => 'edit', 'stock' => 'edit'];
        $delivery = $this->findDepartment($this->addDepartment(' Delivery ', $areas, false)->assertCreated(), 'Delivery');
        $this->assertSame('none', $delivery['permissions']['areas']['reports']);

        $this->addDepartment('Delivery', $areas, false)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        $this->addDepartment('Bad', ['rockets' => 'edit'], false)->assertUnprocessable();
        $this->addDepartment('Bad', ['sales' => 'owner'], false)->assertUnprocessable();

        $systemId = $list[0]['department_id'];
        $this->as($this->owner)->deleteJson(self::DEPARTMENTS_URL."/{$systemId}")->assertConflict();

        $deliveryId = $delivery['department_id'];
        $this->as($this->owner)->deleteJson(self::DEPARTMENTS_URL."/{$deliveryId}")->assertOk();
        $this->assertSoftDeleted('departments', ['department_id' => $deliveryId]);

        // Adding the deleted name again brings the same row back.
        $restored = $this->findDepartment($this->addDepartment('Delivery', ['sales' => 'view'], true)->assertCreated(), 'Delivery');
        $this->assertSame($deliveryId, $restored['department_id']);
        $this->assertTrue($restored['permissions']['money']);

        $this->startTrial();
        $this->inviteEmployee('neha@example.test', $deliveryId)->assertCreated();
        $this->as($this->owner)->deleteJson(self::DEPARTMENTS_URL."/{$deliveryId}")->assertConflict();
    }

    public function test_an_invite_is_accepted_by_the_verified_email_and_feeds_the_access_map(): void
    {
        $salesCounter = $this->departmentId('Sales counter');

        // No plan yet: nobody can be invited.
        $this->inviteEmployee('neha@example.test', $salesCounter)->assertConflict();

        $this->startTrial();
        $this->inviteEmployee('Neha@Example.test', $salesCounter, ['areas' => ['stock' => 'edit']])->assertCreated();
        $employeeId = $this->employeeId('neha@example.test');
        $this->assertSame(1, Notification::query()->where('event_name', 'staff_invite')->count());

        $listed = $this->as($this->owner)
            ->getJson($this->staffUrl())
            ->assertOk()
            ->assertJsonPath('data.seats.used', 2)
            ->assertJsonPath('data.seats.limit', 5)
            ->json('data.employees.0');
        $this->assertSame('neha@example.test', $listed['email']);
        $this->assertSame('invited', $listed['status']);
        $this->assertNull($listed['name']);
        $this->assertSame('edit', $listed['access']['areas']['sales']);
        $this->assertSame('edit', $listed['access']['areas']['stock']);

        $this->inviteEmployee('neha@example.test', $salesCounter)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
        $this->as($this->owner)
            ->postJson($this->staffUrl(), ['email' => $this->owner->email, 'role' => 'partner'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $stranger = User::factory()->create();
        $this->as($stranger)->getJson('/api/v1/client/invites')->assertOk()->assertJsonCount(0, 'data');
        $this->as($stranger)->postJson("/api/v1/client/invites/{$employeeId}/accept")->assertNotFound();

        $neha = User::factory()->create(['email' => 'neha@example.test', 'name' => 'Neha Gupta']);
        $this->as($neha)
            ->getJson('/api/v1/client/invites')
            ->assertOk()
            ->assertJsonPath('data.0.business_name', 'Gupta Traders');
        $this->as($neha)->postJson("/api/v1/client/invites/{$employeeId}/accept")->assertOk()->assertJsonCount(0, 'data');
        $this->as($neha)->postJson("/api/v1/client/invites/{$employeeId}/accept")->assertNotFound();

        $clientId = Client::query()->value('client_id');
        $handler = app(PermissionHandler::class);
        $access = $handler->forClient($neha, $clientId)[$this->businessId];

        $this->assertSame('employee', $access['role']);
        $this->assertTrue($handler->can($access, 'stock', 'edit'));
        $this->assertFalse($handler->can($access, 'stock', 'approve'));
        $this->assertFalse($handler->can($access, 'purchases', 'view'));
        $this->assertFalse($handler->canSeeMoney($access));
        $this->assertSame('owner', $handler->forClient($this->owner, $clientId)[$this->businessId]['role']);

        // A change drops the cached map at once.
        $this->as($this->owner)->putJson($this->staffUrl("/{$employeeId}"), ['role' => 'partner'])->assertOk();
        $this->assertTrue($handler->canSeeMoney($handler->forClient($neha, $clientId)[$this->businessId]));

        $this->as($this->owner)->patchJson($this->staffUrl("/{$employeeId}/status"), ['status' => 'disabled'])->assertOk();
        $this->assertSame([], $handler->forClient($neha, $clientId));

        $this->as($this->owner)->patchJson($this->staffUrl("/{$employeeId}/status"), ['status' => 'active'])->assertOk();
        $this->assertArrayHasKey($this->businessId, $handler->forClient($neha, $clientId));
    }

    public function test_seats_follow_the_plan_and_invites_are_resent_removed_and_restored(): void
    {
        $this->startTrial();
        $warehouse = $this->departmentId('Warehouse');

        $ids = [];
        foreach ([1, 2, 3, 4] as $number) {
            $this->inviteEmployee("staff{$number}@example.test", $warehouse)->assertCreated();
            $ids[] = $this->employeeId("staff{$number}@example.test");
        }

        $this->inviteEmployee('staff5@example.test', $warehouse)
            ->assertConflict()
            ->assertJsonPath('message', 'Your plan allows 5 users including you. Remove someone or upgrade the plan first.');

        // A resend right after the invite waits for the email gap.
        $this->as($this->owner)->postJson($this->staffUrl("/{$ids[0]}/resend"))->assertTooManyRequests();
        $this->travel(31)->seconds();
        $this->travel(2)->days();
        $this->as($this->owner)->postJson($this->staffUrl("/{$ids[0]}/resend"))->assertOk();
        $this->assertEquals(now()->addDays(7)->startOfSecond(), Employee::query()->find($ids[0])->invite_expires_at);

        $this->as($this->owner)
            ->deleteJson($this->staffUrl("/{$ids[1]}"))
            ->assertOk()
            ->assertJsonPath('data.seats.used', 4);
        $this->assertSoftDeleted('employees', ['employee_id' => $ids[1]]);

        $this->as($this->owner)
            ->getJson($this->staffUrl('?removed=1'))
            ->assertOk()
            ->assertJsonPath('data.employees.0.employee_id', $ids[1]);

        $this->travel(31)->seconds();
        $this->as($this->owner)
            ->postJson($this->staffUrl("/{$ids[1]}/restore"))
            ->assertOk()
            ->assertJsonPath('data.seats.used', 5);
        $this->assertSame('invited', Employee::query()->find($ids[1])->status);

        // Another person never reaches this business or its staff: without an account they must choose one first.
        $other = User::factory()->create();
        $this->as($other)->getJson($this->staffUrl())->assertForbidden();
        $this->as($other)->deleteJson($this->staffUrl("/{$ids[2]}"))->assertForbidden();
    }

    private function staffUrl(string $suffix = ''): string
    {
        return "/api/v1/client/businesses/{$this->businessId}/employees{$suffix}";
    }

    private function addDepartment(string $name, array $areas, bool $canSeeMoney): TestResponse
    {
        return $this->as($this->owner)->postJson(self::DEPARTMENTS_URL, [
            'name' => $name,
            'permissions' => ['areas' => $areas, 'money' => $canSeeMoney],
        ]);
    }

    private function findDepartment(TestResponse $response, string $name): array
    {
        return collect($response->json('data.departments'))->firstWhere('name', $name);
    }

    private function inviteEmployee(string $email, int $departmentId, ?array $permissions = null): TestResponse
    {
        return $this->as($this->owner)->postJson($this->staffUrl(), [
            'email' => $email,
            'role' => 'employee',
            'department_id' => $departmentId,
            'permissions' => $permissions,
        ]);
    }

    private function employeeId(string $email): int
    {
        return Employee::query()->where('email', $email)->value('employee_id');
    }

    private function startTrial(): void
    {
        $this->as($this->owner)->postJson("/api/v1/client/businesses/{$this->businessId}/trial")->assertOk();
    }

    private function departmentId(string $name): int
    {
        return Department::query()->where('name', $name)->value('department_id');
    }

    /** Signed in and tied to the given client; by default the person's own account (none yet = not chosen). */
    private function as(User $user, ?int $clientId = null): static
    {
        $this->app['auth']->forgetGuards();

        $token = new PersonalAccessToken([
            'name' => 'test-session',
            'abilities' => ['user'],
            'bound_client_id' => $clientId ?? Client::query()->where('user_id', $user->user_id)->value('client_id'),
        ]);
        // Sanctum::actingAs would swap in a mock token without the workplace, so the guard gets this one directly.
        $user->withAccessToken($token);
        $this->app['auth']->guard('sanctum')->setUser($user);
        $this->app['auth']->shouldUse('sanctum');

        return $this;
    }
}
