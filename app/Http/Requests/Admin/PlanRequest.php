<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Admin panel → Plans & prices: a paid plan (months) or the free trial (days, 1-365).
 */
final class PlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'store' => $this->paidRules(null),
            'update' => $this->planBeingEdited()->is_trial ? $this->trialRules() : $this->paidRules($this->planBeingEdited()),
            'changeSaleStatus' => ['is_active' => ['required', 'boolean']],
            // Deleting cannot be undone: the admin re-enters their own password.
            'destroy' => ['password' => ['required', 'string', 'current_password:sanctum']],
            default => [],
        };
    }

    private function paidRules(?Plan $plan): array
    {
        return [
            'plan_name' => [
                'required',
                'string',
                'max:50',
                Rule::notIn(['Free trial']),
                Rule::unique('plans')
                    ->where('duration_count', $this->integer('duration_count'))
                    ->where('duration_unit', 'month')
                    ->withoutTrashed()
                    ->ignore($plan?->plan_id, 'plan_id'),
            ],
            'duration_count' => ['required', 'integer', 'min:1', 'max:120'],
            'price' => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'strike_price' => ['nullable', 'numeric', 'gt:price', 'max:9999999999'],
            ...$this->limitRules(),
        ];
    }

    private function trialRules(): array
    {
        return ['duration_count' => ['required', 'integer', 'min:1', 'max:365'], ...$this->limitRules()];
    }

    private function limitRules(): array
    {
        return [
            'max_users' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'max_warehouses' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:255'],
        ];
    }

    private function planBeingEdited(): Plan
    {
        return Plan::cached()->firstWhere('plan_id', (int) $this->route('plan')) ?? abort(404);
    }

    public function messages(): array
    {
        return [
            'plan_name.unique' => 'This tier already has a plan for that many months.',
            'plan_name.not_in' => 'That name is kept for the free trial.',
            'strike_price.gt' => 'The strike price must be higher than the price.',
            'password.current_password' => 'The password is incorrect.',
        ];
    }
}
