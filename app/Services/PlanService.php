<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\ApplicationLog;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Shared by the admin panel (list and edit paid plans + the one free trial) and the client portal (plans on sale); every read from the cache.
 */
final class PlanService extends BaseService
{
    /** Columns a plan answers with; nothing else leaves the server. */
    private const RESPONSE_FIELDS = [
        'plan_id',
        'plan_name',
        'duration_count',
        'duration_unit',
        'price',
        'strike_price',
        'max_users',
        'max_warehouses',
        'features',
        'is_trial',
        'is_active',
        'sort_order',
    ];

    /** @return array{trial: array<string, mixed>|null, plans: list<array<string, mixed>>} */
    public function listForAdmin(): array
    {
        $plans = Plan::cached()->sortBy('sort_order');

        return [
            'trial' => ($trial = $plans->firstWhere('is_trial', true)) ? $this->formatPlan($trial) : null,
            'plans' => $plans->where('is_trial', false)->map($this->formatPlan(...))->values()->all(),
        ];
    }

    /** Active paid plans, and the trial only while this client has not used it. */
    public function listForSale(bool $isTrialUsed): array
    {
        $plans = Plan::cached()->where('is_active', true)->sortBy('sort_order');
        $trial = $isTrialUsed ? null : $plans->firstWhere('is_trial', true);

        return [
            'trial' => $trial ? $this->formatPlan($trial) : null,
            'plans' => $plans->where('is_trial', false)->map($this->formatPlan(...))->values()->all(),
        ];
    }

    public function createPaidPlan(array $data): array
    {
        // A new plan goes last unless the admin gives its place.
        $sortOrder = $data['sort_order'] ?? min(255, (int) Plan::cached()->max('sort_order') + 1);
        $attributes = [...$data, 'sort_order' => $sortOrder, 'duration_unit' => 'month', 'is_trial' => false, 'is_active' => true];

        // A deleted plan of the same tier + duration holds the unique key: bring that row back with the new values.
        $plan = $this->applyFilters(Plan::onlyTrashed(), [
            'plan_name' => $data['plan_name'],
            'duration_count' => $data['duration_count'],
            'duration_unit' => 'month',
        ])->first();
        if ($plan) {
            $plan->fill([...$attributes, 'deleted_at' => null])->save();
        } else {
            $plan = Plan::query()->create($attributes);
        }
        ApplicationLog::record('plans', 'created', $plan->plan_id, $this->formatPlan($plan));

        return $this->formatPlan($plan);
    }

    /** The trial keeps its name, price 0 and unit day; a new length applies to new trials only (running ones keep their ends_at). */
    public function updatePlan(int $planId, array $data): array
    {
        return DB::transaction(function () use ($planId, $data): array {
            $plan = Plan::query()->lockForUpdate()->findOrFail($planId);
            $changes = $this->applyChanges($plan, $plan->is_trial ? [...$data, 'price' => 0, 'strike_price' => null] : $data);

            if ($changes !== []) {
                $plan->save();
                ApplicationLog::record('plans', 'updated', $plan->plan_id, $changes);
            }

            return $this->formatPlan($plan);
        });
    }

    /** One conditional UPDATE: 0 rows = already in that state, nothing logged. */
    public function changeSaleStatus(int $planId, bool $isActive): array
    {
        $plan = Plan::query()->findOrFail($planId);
        $changed = $this->applyFilters(Plan::query(), [
            'plan_id' => $planId,
            'is_active' => ! $isActive,
        ])->update([
            'is_active' => $isActive,
            'updated_by' => $this->authUser?->getKey() ?? Admin::AUTOMATED_SYSTEM_ID,
            'updated_at' => now(),
        ]);

        if ($changed === 0) {
            throw new ApiException($isActive ? 'This plan is already on sale.' : 'This plan is already off sale.', 409);
        }
        Plan::flushCache();
        ApplicationLog::record('plans', $isActive ? 'enabled' : 'disabled', $planId, ['is_active' => ['old' => ! $isActive, 'new' => $isActive]]);

        return $this->formatPlan($plan->setAttribute('is_active', $isActive));
    }

    /**
     * Soft delete: hidden from the panel and buyers; subscriptions that bought it keep the row and their meta snapshot.
     *
     * @throws ApiException 409 for the free trial (switch it off instead)
     */
    public function deletePlan(int $planId): void
    {
        $plan = Plan::cached()->firstWhere('plan_id', $planId) ?? throw new ApiException('This plan no longer exists.', 404);
        if ($plan->is_trial) {
            throw new ApiException('The free trial cannot be deleted; switch it off instead.', 409);
        }

        $plan->delete();
        ApplicationLog::record('plans', 'deleted', $planId, $plan->only(['plan_name', 'duration_count', 'duration_unit', 'price', 'strike_price']));
    }

    /** Old → new of every field that really changes. */
    private function applyChanges(Plan $plan, array $data): array
    {
        $plan->fill($data);

        $changedFields = array_keys($plan->getDirty());

        return array_map(
            static fn (string $field): array => ['old' => $plan->getOriginal($field), 'new' => $plan->{$field}],
            array_combine($changedFields, $changedFields),
        );
    }

    private function formatPlan(Plan $plan): array
    {
        $row = $plan->only(self::RESPONSE_FIELDS);
        $months = $plan->duration_unit === 'month' ? $plan->duration_count : null;

        // Per-month price shows the saving of a longer plan without any maths in the frontend.
        return [...$row, 'price_per_month' => $months ? round((float) $plan->price / $months, 2) : null];
    }
}
