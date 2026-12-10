<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Country;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\ApplicationDataSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** One owner with one business on trial, and Neha on its Sales counter: the starting point of every business-module test. */
trait WorksInBusiness
{
    private User $owner;

    private User $neha;

    private int $businessId;

    private int $warehouseId;

    private function setUpBusiness(): void
    {
        Cache::flush();
        Queue::fake();

        $seeder = new ApplicationDataSeeder;
        $seeder->currencies();
        $seeder->countries();
        $seeder->plans();
        $seeder->templates();

        $this->owner = User::factory()->create(['name' => 'Rakesh Sharma']);
        $this->neha = User::factory()->create(['email' => 'neha@example.test', 'name' => 'Neha Gupta']);

        $ownerToken = $this->signIn($this->owner);
        $this->businessId = $this->asToken($ownerToken)->postJson('/api/v1/client/businesses', [
            'name' => 'Sharma Medicals',
            'business_type' => 'general',
            'billing_address_line1' => '12 MG Road',
            'billing_city' => 'Pune',
            'billing_country_id' => Country::cached()->firstWhere('country_code', 'IN')->country_id,
            'is_delivery_same_as_billing' => true,
        ])->assertCreated()->json('data.business_id');
        $this->warehouseId = Warehouse::query()->where('business_id', $this->businessId)->value('warehouse_id');

        // Sales counter: Sales / Orders / Customers = edit, Products / Stock = view, Vendors = none, no money.
        $this->asToken($ownerToken)->postJson("/api/v1/client/businesses/{$this->businessId}/trial")->assertOk();
        $this->asToken($ownerToken)->postJson($this->url('/employees'), [
            'email' => 'neha@example.test',
            'role' => 'employee',
            'department_id' => Department::query()->where('name', 'Sales counter')->value('department_id'),
        ])->assertCreated();
        $nehaToken = $this->signIn($this->neha);
        $this->asToken($nehaToken)->postJson('/api/v1/client/invites/'.Employee::query()->value('employee_id').'/accept')->assertOk();
    }

    /** A path under this business's client API. */
    private function url(string $path): string
    {
        return "/api/v1/client/businesses/{$this->businessId}{$path}";
    }

    private function signIn(User $user): string
    {
        return $this->resetAuth()
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->json('data.access_token');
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

    /** Queries one GET under this business runs. */
    private function queriesOf(string $token, string $path): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->asToken($token)->getJson($this->url($path))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
