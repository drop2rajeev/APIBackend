<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Business;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → customer / vendor list filters, the party form and its addresses; emails lowercase, GSTIN uppercase, phones digits only.
 */
final class PartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (['name', 'q', 'email', 'gstin', 'phone'] as $field) {
            if (is_string($this->input($field))) {
                $clean[$field] = preg_replace('/\s+/', ' ', trim($this->input($field)));
            }
        }
        if (isset($clean['email'])) {
            $clean['email'] = Str::lower($clean['email']);
        }
        if (isset($clean['gstin'])) {
            $clean['gstin'] = Str::upper($clean['gstin']);
        }
        // "98765 43210" and "98765-43210" are the same number.
        if (isset($clean['phone'])) {
            $clean['phone'] = preg_replace('/[\s\-()]/', '', $clean['phone']);
        }
        $this->merge($clean);
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'q' => ['nullable', 'string', 'max:100'],
                'type' => ['nullable', Rule::in(['customer', 'referrer'])],
                'dues' => ['nullable', Rule::in(['owes', 'owed'])],
                'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            ],
            'store' => [
                ...$this->partyRules(false),
                'address' => ['nullable', 'array'],
                ...$this->addressRules('address.', 'nullable'),
            ],
            'update' => $this->partyRules(true),
            'storeAddress', 'updateAddress' => $this->addressRules('', 'required'),
            default => [],
        };
    }

    /** On edit every role flag arrives as the form shows it, so "no role left" can be refused. */
    private function partyRules(bool $isEdit): array
    {
        $flag = [$isEdit ? 'required' : 'sometimes', 'boolean'];

        return [
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'regex:'.BusinessRequest::PHONE],
            'email' => ['nullable', 'email', 'max:150'],
            'gstin' => ['nullable', 'string', 'regex:'.BusinessRequest::GSTIN],
            'is_customer' => $flag,
            'is_supplier' => $flag,
            'is_referrer' => $flag,
            'referred_by_party_id' => ['nullable', 'integer'],
        ];
    }

    private function addressRules(string $prefix, string $presence): array
    {
        $required = $presence === 'required' ? 'required' : "required_with:{$prefix}city";

        return [
            "{$prefix}label" => ['nullable', 'string', 'max:30'],
            "{$prefix}contact_phone" => ['nullable', 'regex:'.BusinessRequest::PHONE],
            "{$prefix}address_line1" => [$required, 'string', 'max:191'],
            "{$prefix}address_line2" => ['nullable', 'string', 'max:191'],
            "{$prefix}city" => [$presence === 'required' ? 'required' : "required_with:{$prefix}address_line1", 'string', 'max:100'],
            "{$prefix}state_code" => ['nullable', Rule::in(array_map('strval', array_keys(Business::GST_STATES)))],
            "{$prefix}pincode" => ['nullable', 'regex:'.BusinessRequest::PINCODE],
            "{$prefix}country_code" => ['nullable', 'string', 'size:2', 'alpha'],
            "{$prefix}is_billing" => ['sometimes', 'boolean'],
            "{$prefix}is_delivery" => ['sometimes', 'boolean'],
            "{$prefix}is_default" => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a mobile number of 10 to 15 digits.',
            'gstin.regex' => 'Enter a valid 15-character GSTIN, e.g. 27ABCDE1234F1Z5.',
        ];
    }
}
