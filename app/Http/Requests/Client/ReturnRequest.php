<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → return list filters, a return request (lines of the sale, reason) and its refund.
 */
final class ReturnRequest extends FormRequest
{
    public const REASONS = ['damaged', 'wrong_item', 'not_needed', 'expired', 'other'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'status' => ['nullable', Rule::in(['requested', 'approved', 'received', 'refunded', 'rejected'])],
                'method' => ['nullable', Rule::in(['cash', 'bank', 'credit_note', 'account'])],
                'order_id' => ['nullable', 'integer'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'store' => [
                'return_reason' => ['required', Rule::in(self::REASONS)],
                'remarks' => ['nullable', 'string', 'max:255'],
                'items' => ['required', 'array', 'min:1', 'max:200'],
                'items.*.order_item_id' => ['required', 'integer', 'distinct'],
                'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
                'items.*.is_restocked' => ['nullable', 'boolean'],
            ],
            'reject' => ['remarks' => ['nullable', 'string', 'max:255']],
            'refund' => [
                'refund_method' => ['required', Rule::in(['cash', 'bank', 'credit_note', 'account'])],
                'transaction_reference' => ['nullable', 'string', 'max:100'],
            ],
            default => [],
        };
    }
}
