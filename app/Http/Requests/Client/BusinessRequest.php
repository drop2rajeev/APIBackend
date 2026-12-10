<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Business;
use App\Models\Country;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → business details, its billing / delivery address and logo; lists come from code or the cache, never a query per field.
 */
final class BusinessRequest extends FormRequest
{
    private const GSTIN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    private const PHONE = '/^\+?[0-9]{10,15}$/';

    private const PINCODE = '/^[0-9A-Za-z -]{3,10}$/';

    public function authorize(): bool
    {
        return true;
    }

    /** Emails lowercase, GSTIN uppercase, spaces trimmed, before any rule runs. */
    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (['email', 'billing_email', 'delivery_email'] as $field) {
            if (is_string($this->input($field))) {
                $clean[$field] = Str::lower(trim($this->input($field)));
            }
        }
        if (is_string($this->input('gstin'))) {
            $clean['gstin'] = Str::upper(trim($this->input('gstin')));
        }
        $this->merge($clean);
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'store' => [...$this->businessRules(), ...$this->addressRules()],
            'update' => $this->businessRules(),
            'updateAddress' => $this->addressRules(),
            'uploadLogo' => [
                'logo' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=4000,max_height=4000'],
            ],
            default => [],
        };
    }

    private function businessRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'business_type' => ['required', Rule::in(array_keys(Business::BUSINESS_TYPES))],
            'gstin' => ['nullable', 'string', 'regex:'.self::GSTIN],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'phone' => ['nullable', 'regex:'.self::PHONE],
        ];
    }

    private function addressRules(): array
    {
        $countryIds = Country::cached()->where('is_active', true)->pluck('country_id')->all();
        $stateCodes = array_map('strval', array_keys(Business::GST_STATES));
        $delivery = 'required_if:is_delivery_same_as_billing,false';

        return [
            'billing_email' => ['nullable', 'email:rfc', 'max:150'],
            'billing_phone' => ['nullable', 'regex:'.self::PHONE],
            'billing_address_line1' => ['required', 'string', 'max:191'],
            'billing_address_line2' => ['nullable', 'string', 'max:191'],
            'billing_city' => ['required', 'string', 'max:100'],
            'billing_state_code' => ['nullable', Rule::in($stateCodes)],
            'billing_pincode' => ['nullable', 'regex:'.self::PINCODE],
            'billing_country_id' => ['required', 'integer', Rule::in($countryIds)],
            'is_delivery_same_as_billing' => ['required', 'boolean'],
            'delivery_email' => ['nullable', 'email:rfc', 'max:150'],
            'delivery_phone' => ['nullable', 'regex:'.self::PHONE],
            'delivery_address_line1' => ['nullable', $delivery, 'string', 'max:191'],
            'delivery_address_line2' => ['nullable', 'string', 'max:191'],
            'delivery_city' => ['nullable', $delivery, 'string', 'max:100'],
            'delivery_state_code' => ['nullable', Rule::in($stateCodes)],
            'delivery_pincode' => ['nullable', 'regex:'.self::PINCODE],
            'delivery_country_id' => ['nullable', $delivery, 'integer', Rule::in($countryIds)],
        ];
    }

    public function messages(): array
    {
        return [
            'gstin.regex' => 'Enter a valid 15-character GSTIN, e.g. 27ABCDE1234F1Z5.',
            '*.regex' => 'Enter a valid :attribute.',
            'logo.max' => 'The logo must be 1 MB or smaller.',
            'required_if' => 'Enter the :attribute, or tick "Delivery address same as billing".',
        ];
    }

    public function attributes(): array
    {
        return [
            'billing_address_line1' => 'billing address',
            'billing_city' => 'billing city',
            'billing_country_id' => 'billing country',
            'billing_phone' => 'billing phone',
            'billing_pincode' => 'billing PIN code',
            'delivery_address_line1' => 'delivery address',
            'delivery_city' => 'delivery city',
            'delivery_country_id' => 'delivery country',
            'delivery_phone' => 'delivery phone',
            'delivery_pincode' => 'delivery PIN code',
        ];
    }
}
