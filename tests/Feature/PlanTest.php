<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ApplicationLog;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\ApplicationDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Admin → Plans & prices: paid plans, the one free trial, audit rows, and the cached client list. */
final class PlanTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $seeder = new ApplicationDataSeeder;
        $seeder->currencies();
        $seeder->countries();
        $seeder->plans();
        $admin = Admin::query()->create(['name' => 'Admin', 'email' => 'plans-admin@example.test', 'password' => 'password', 'email_verified_at' => now()]);
        $this->token = $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->json('data.access_token');
    }

    public function test_the_list_has_one_trial_and_every_paid_plan_from_the_cache(): void
    {
        $this->asAdmin()->getJson('/api/v1/admin/plans')->assertOk();

        DB::enableQueryLog();
        $response = $this->asAdmin()->getJson('/api/v1/admin/plans')->assertOk();
        $planQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'plans'));
        DB::disableQueryLog();

        $response->assertJsonPath('data.trial.duration_count', 30)->assertJsonPath('data.trial.duration_unit', 'day')->assertJsonCount(18, 'data.plans');
        $this->assertCount(0, $planQueries);
    }

    public function test_the_trial_length_is_set_in_days_and_logged_and_keeps_price_zero(): void
    {
        $trialId = Plan::query()->where('is_trial', true)->value('plan_id');

        $this->asAdmin()->putJson("/api/v1/admin/plans/{$trialId}", ['duration_count' => 15, 'price' => 999, 'max_users' => 3])
            ->assertOk()->assertJsonPath('data.duration_count', 15)->assertJsonPath('data.price', '0.00');
        $this->asAdmin()->putJson("/api/v1/admin/plans/{$trialId}", ['duration_count' => 400])->assertStatus(422);

        $log = ApplicationLog::query()->where('module_name', 'plans')->sole();
        $this->assertEquals(['old' => 30, 'new' => 15], $log->changed_values['duration_count']);
        $this->assertSame(1, Plan::query()->where('is_trial', true)->count());
    }

    public function test_a_paid_plan_is_added_edited_and_switched_off_with_rules_from_the_backend(): void
    {
        $created = $this->asAdmin()->postJson('/api/v1/admin/plans', ['plan_name' => 'Gold', 'duration_count' => 12, 'price' => 12000, 'strike_price' => 15000, 'max_users' => 10])
            ->assertCreated()->assertJsonPath('data.duration_unit', 'month')->assertJsonPath('data.price_per_month', 1000);
        $planId = $created->json('data.plan_id');

        $this->asAdmin()->postJson('/api/v1/admin/plans', ['plan_name' => 'Gold', 'duration_count' => 12, 'price' => 1])->assertStatus(422)->assertJsonPath('message', 'This tier already has a plan for that many months.');
        $this->asAdmin()->postJson('/api/v1/admin/plans', ['plan_name' => 'Free trial', 'duration_count' => 1, 'price' => 1])->assertStatus(422);
        $this->asAdmin()->postJson('/api/v1/admin/plans', ['plan_name' => 'Cheap', 'duration_count' => 1, 'price' => 500, 'strike_price' => 400])->assertStatus(422);

        $this->asAdmin()->patchJson("/api/v1/admin/plans/{$planId}/status", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->asAdmin()->patchJson("/api/v1/admin/plans/{$planId}/status", ['is_active' => false])->assertStatus(409);

        $this->assertSame(['created', 'disabled'], ApplicationLog::query()->where('module_name', 'plans')->orderBy('application_log_id')->pluck('action')->all());
        $this->assertFalse(collect($this->asAdmin()->getJson('/api/v1/admin/plans')->json('data.plans'))->firstWhere('plan_id', $planId)['is_active']);
        $this->assertSame(19, Plan::query()->whereKey($planId)->value('sort_order'));
    }

    public function test_a_paid_plan_is_soft_deleted_with_the_password_and_comes_back_when_added_again(): void
    {
        $plan = Plan::query()->where('plan_name', 'Base')->where('duration_count', 3)->sole();
        $trial = Plan::query()->where('is_trial', true)->sole();

        $this->asAdmin()->deleteJson("/api/v1/admin/plans/{$plan->plan_id}", ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->asAdmin()->deleteJson("/api/v1/admin/plans/{$trial->plan_id}", ['password' => 'password'])->assertConflict();
        $this->asAdmin()->deleteJson("/api/v1/admin/plans/{$plan->plan_id}", ['password' => 'password'])->assertOk();

        $this->assertSoftDeleted('plans', ['plan_id' => $plan->plan_id]);
        $this->assertNotContains($plan->plan_id, array_column($this->asAdmin()->getJson('/api/v1/admin/plans')->json('data.plans'), 'plan_id'));
        $this->assertEquals(['plan_name' => 'Base', 'duration_count' => 3, 'duration_unit' => 'month', 'price' => '1419.00', 'strike_price' => '1497.00'], ApplicationLog::query()->where('action', 'deleted')->sole()->changed_values);

        $this->asAdmin()->postJson('/api/v1/admin/plans', ['plan_name' => 'Base', 'duration_count' => 3, 'price' => 1399])->assertCreated()->assertJsonPath('data.plan_id', $plan->plan_id);
        $this->assertNotSoftDeleted('plans', ['plan_id' => $plan->plan_id, 'price' => 1399]);
    }

    public function test_only_an_admin_token_reaches_the_admin_plans_and_a_client_sees_only_plans_on_sale(): void
    {
        $user = User::factory()->create();
        $userToken = $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.access_token');
        Plan::query()->where('plan_name', 'Base')->where('duration_count', 1)->first()->update(['is_active' => false]);

        $this->resetAuth()->withToken($userToken)->getJson('/api/v1/admin/plans')->assertForbidden();
        $this->resetAuth()->withToken($userToken)->getJson('/api/v1/client/plans')
            ->assertOk()->assertJsonCount(17, 'data.plans')->assertJsonPath('data.trial.duration_count', 30);
    }

    private function asAdmin(): static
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
