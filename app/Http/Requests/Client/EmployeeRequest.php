<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → invite / change a partner or employee of a business; the department and the giver's own access are checked in the service.
 */
final class EmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => ['removed' => ['sometimes', 'boolean']],
            'store' => ['email' => ['required', 'email:rfc', 'max:150'], ...$this->accessRules()],
            'update' => $this->accessRules(),
            'setStatus' => ['status' => ['required', Rule::in(['active', 'disabled'])]],
            default => [],
        };
    }

    private function accessRules(): array
    {
        return [
            'role' => ['required', Rule::in(Employee::ROLES)],
            'department_id' => ['exclude_if:role,partner', 'required', 'integer'],
            ...DepartmentRequest::permissionRules('permissions', false),
        ];
    }

    public function messages(): array
    {
        return [
            'department_id.required' => 'Pick a department for this employee.',
            'permissions.areas.*.in' => 'Pick none, view, edit or approve.',
        ];
    }
}
