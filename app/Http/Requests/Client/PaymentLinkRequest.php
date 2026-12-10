<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → payment link list filters and a new link (for an order's due, or a customer on account).
 */
final class PaymentLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'status' => ['nullable', Rule::in(['created', 'paid', 'expired', 'cancelled'])],
                'order_id' => ['nullable', 'integer'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'store' => [
                'order_id' => ['required_without:party_id', 'nullable', 'integer'],
                'party_id' => ['required_without:order_id', 'nullable', 'integer'],
                'amount' => ['nullable', 'numeric', 'min:1', 'max:9999999999', 'decimal:0,2'],
                'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            ],
            default => [],
        };
    }
}
