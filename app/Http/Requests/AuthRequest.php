<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Input of every Auth endpoint; rules() picks the action's own rules.
 */
final class AuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'login' => [
                'email' => ['required', 'email:rfc', 'max:150'],
                'password' => ['required', 'string', 'max:255'],
                ...$this->deviceRules(),
            ],
            'register' => $this->registerRules(),
            'socialCallback' => [
                'code' => ['required', 'string', 'max:2048'],
                ...$this->deviceRules(),
            ],
            'refresh' => [
                'push_token' => ['nullable', 'string', 'max:255'],
            ],
            'forgotPassword' => [
                'email' => ['required', 'email:rfc', 'max:150'],
            ],
            'resetPassword' => [
                'email' => ['required', 'email:rfc', 'max:150'],
                'token' => ['required', 'string', 'max:255'],
                'password' => ['required', 'confirmed', Password::min(8)],
            ],
            default => [],
        };
    }

    /** Device fields of a sign-in, null when the app did not send them. */
    public function device(): array
    {
        return $this->safe()->only([
            'device_id', 'device_type', 'device_name', 'push_token',
        ]);
    }

    /** Emails compare lowercase; a phone keeps only digits and a leading +. */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');
        $phone = $this->input('phone');

        $this->merge(array_filter([
            'email' => is_string($email) ? Str::lower(trim($email)) : null,
            'phone' => is_string($phone) ? (string) preg_replace('/[\s\-()]/', '', $phone) : null,
        ], static fn ($value) => $value !== null));
    }

    private function registerRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'regex:/^\+?\d{8,15}$/', 'unique:users,phone'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ];
    }

    private function deviceRules(): array
    {
        return [
            'device_id' => ['nullable', 'string', 'max:191'],
            'device_type' => ['nullable', 'in:android,ios,web'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'push_token' => ['nullable', 'string', 'max:255'],
        ];
    }
}
