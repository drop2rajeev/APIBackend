<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → credit note list filters and a credit note given by hand.
 */
final class CreditNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'status' => ['nullable', Rule::in(['open', 'used', 'expired', 'cancelled'])],
                'source' => ['nullable', Rule::in(['return', 'manual'])],
                'party_id' => ['nullable', 'integer'],
                'q' => ['nullable', 'string', 'max:30'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'store' => [
                'party_id' => ['required', 'integer'],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
                'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
                'remarks' => ['nullable', 'string', 'max:255'],
            ],
            default => [],
        };
    }
}
