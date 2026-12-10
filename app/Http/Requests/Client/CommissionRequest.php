<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → commission list filters, setting one on an order (fixed or percent) and paying payable ones out.
 */
final class CommissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'status' => ['nullable', Rule::in(['pending', 'payable', 'paid', 'cancelled'])],
                'party_id' => ['nullable', 'integer'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'update' => [
                'party_id' => ['required', 'integer'],
                'commission_basis' => ['required', Rule::in(['fixed', 'order_amount', 'profit'])],
                'commission_amount' => ['required_if:commission_basis,fixed', 'nullable', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
                'commission_rate' => ['required_unless:commission_basis,fixed', 'nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            ],
            'pay' => [
                'commission_ids' => ['required', 'array', 'min:1', 'max:100'],
                'commission_ids.*' => ['integer', 'distinct'],
                'payment_method' => ['required', Rule::in(array_diff(Payment::TYPED_METHODS, ['card']))],
                'transaction_reference' => ['nullable', 'string', 'max:100'],
            ],
            default => [],
        };
    }
}
