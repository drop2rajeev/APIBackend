<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Department;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → a department's name and access (areas × level + money); unknown areas and levels are refused.
 */
final class DepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => preg_replace('/\s+/', ' ', trim($this->input('name')))]);
        }
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'store', 'update' => [
                'name' => ['required', 'string', 'max:50'],
                ...self::permissionRules('permissions', true),
            ],
            default => [],
        };
    }

    /** Shared with EmployeeRequest: a department's access, or one person's changes on top of it. */
    public static function permissionRules(string $field, bool $isRequired): array
    {
        $presence = $isRequired ? 'required' : 'sometimes';

        return [
            $field => [$isRequired ? 'required' : 'nullable', 'array:areas,money'],
            "{$field}.areas" => [$presence, 'array:'.implode(',', array_keys(Department::AREAS))],
            "{$field}.areas.*" => ['required', Rule::in(Department::LEVELS)],
            "{$field}.money" => [$presence, 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['*.areas.*.in' => 'Pick none, view, edit or approve.', '*.areas.array' => 'Unknown area.'];
    }
}
