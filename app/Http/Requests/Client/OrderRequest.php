<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → order list filters, holding / changing a bill (GST-inclusive counter prices) and confirming it with the money taken now.
 */
final class OrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The app's Idempotency-Key header counts like the body field, so a retried confirm never sells twice. */
    protected function prepareForValidation(): void
    {
        if ($this->header('Idempotency-Key') && ! $this->filled('idempotency_key')) {
            $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
        }
    }

    public function rules(): array
    {
        $money = ['numeric', 'min:0', 'max:9999999999', 'decimal:0,2'];

        $bill = [
            'customer_party_id' => ['nullable', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'hold_label' => ['nullable', 'string', 'max:30'],
            'order_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'delivery_method' => ['nullable', Rule::in(['pickup', 'delivery'])],
            'delivery_address_id' => ['nullable', 'integer'],
            'shipping_charge' => ['nullable', ...$money],
            'discount_amount' => ['nullable', ...$money],
            'remarks' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.product_batch_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'items.*.unit_price' => ['nullable', ...$money],
            'items.*.discount_amount' => ['nullable', ...$money],
            'confirm' => ['nullable', 'boolean'],
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.payment_method' => ['required', Rule::in([...Payment::TYPED_METHODS, 'credit_note'])],
            'payments.*.credit_note_id' => ['required_if:payments.*.payment_method,credit_note', 'nullable', 'integer'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'payments.*.transaction_reference' => ['nullable', 'string', 'max:100'],
        ];

        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'status' => ['nullable', Rule::in(['draft', 'confirmed', 'cancelled'])],
                'payment' => ['nullable', Rule::in(['unpaid', 'partial', 'paid'])],
                'customer_id' => ['nullable', 'integer'],
                'q' => ['nullable', 'string', 'max:50'],
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'store' => [...$bill, 'idempotency_key' => ['nullable', 'uuid']],
            'update' => $bill,
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one product.',
            'order_date.before_or_equal' => 'An order cannot be dated in the future.',
        ];
    }
}
