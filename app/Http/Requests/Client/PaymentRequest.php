<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → payment list filters, the period summary, recording a payment (against a purchase or on account) and reversing one.
 */
final class PaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The app's Idempotency-Key header counts like the body field, so a retried request never pays twice. */
    protected function prepareForValidation(): void
    {
        if ($this->header('Idempotency-Key') && ! $this->filled('idempotency_key')) {
            $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
        }
    }

    public function rules(): array
    {
        $period = [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];

        return match ($this->route()?->getActionMethod()) {
            'index' => [
                ...$period,
                'direction' => ['nullable', Rule::in(['received', 'paid'])],
                'method' => ['nullable', Rule::in(array_keys(Payment::METHODS))],
                'party_id' => ['nullable', 'integer'],
                'purchase_id' => ['nullable', 'integer'],
                'order_id' => ['nullable', 'integer'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'summary' => $period,
            'store' => [
                'payment_direction' => ['required', Rule::in(['received', 'paid'])],
                'party_id' => ['required_without:reference_id', 'nullable', 'integer'],
                'reference_type' => ['nullable', Rule::in(['purchase', 'order'])],
                'reference_id' => ['required_with:reference_type', 'nullable', 'integer'],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
                'payment_method' => ['required', Rule::in(Payment::TYPED_METHODS)],
                'transaction_reference' => ['nullable', 'string', 'max:100'],
                'payment_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'remarks' => ['nullable', 'string', 'max:255'],
                'idempotency_key' => ['nullable', 'uuid'],
            ],
            'reverse' => ['remarks' => ['nullable', 'string', 'max:255']],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'amount.gt' => 'Enter an amount above zero.',
            'payment_date.before_or_equal' => 'A payment cannot be dated in the future.',
        ];
    }
}
