<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Settings page: profile (name, optional unique phone) and company (financial-year start month) fields.
 */
final class SettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'updateProfile' => [
                'name' => ['required', 'string', 'max:100'],
                'phone' => ['nullable', 'regex:/^\+?[0-9]{10,15}$/', Rule::unique('users', 'phone')->ignore($this->user()?->getKey(), 'user_id')],
            ],
            'updateCompany' => ['fy_start_month' => ['required', 'integer', 'between:1,12']],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid mobile number (10-15 digits, optional +).',
            'phone.unique' => 'This mobile number is already in use.',
        ];
    }
}
