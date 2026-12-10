<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → integration keys; a blank secret keeps the saved one.
 */
final class IntegrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'key_id' => ['nullable', 'string', 'max:100', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/'],
            'key_secret' => ['nullable', 'string', 'max:100'],
            'webhook_secret' => ['nullable', 'string', 'max:100'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['key_id.regex' => 'A Razorpay key id starts with rzp_test_ or rzp_live_.'];
    }
}
