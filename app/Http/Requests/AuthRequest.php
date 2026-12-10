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
                'state' => ['required', 'string', 'max:1024'],
                ...$this->deviceRules(),
            ],
            'refresh' => [
                'push_token' => ['nullable', 'string', 'max:255'],
            ],
            'switchWorkplace' => [
                'client_id' => ['present', 'nullable', 'integer'],
            ],
            'forgotPassword' => [
                'email' => ['required', 'email:rfc', 'max:150'],
            ],
            'resetPassword' => [
                'email' => ['required', 'email:rfc', 'max:150'],
                'token' => ['required', 'string', 'max:255'],
                'password' => ['required', 'confirmed', 'max:72', Password::min(8)],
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

    /** Emails compare lowercase. */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    private function registerRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            // No unique rule: an error would tell anyone the email has an account (the service handles it).
            'email' => ['required', 'email:rfc', 'max:150'],
            'password' => ['required', 'confirmed', 'max:72', Password::min(8)],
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
