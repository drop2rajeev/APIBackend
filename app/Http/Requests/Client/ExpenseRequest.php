<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → expense list filters and the add / change form (multipart, with an optional bill photo or PDF).
 */
final class ExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'type' => ['nullable', Rule::in(array_keys(Expense::TYPES))],
                'category' => ['nullable', 'string', 'max:50'],
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'store', 'update' => [
                'expense_type' => ['required', Rule::in(array_keys(Expense::TYPES))],
                'expense_category' => ['nullable', 'string', 'max:50'],
                'vendor_party_id' => ['nullable', 'integer'],
                'employee_user_id' => ['nullable', 'integer'],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
                'tax_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
                'expense_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'payment_method' => ['required', Rule::in(['cash', 'upi', 'card', 'bank', 'other'])],
                'remarks' => ['nullable', 'string', 'max:255'],
                'bill' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,pdf', 'max:5120'],
                'remove_bill' => ['nullable', 'boolean'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'bill.max' => 'The bill must be 5 MB or smaller.',
            'bill.mimes' => 'The bill must be a photo (PNG, JPG, WebP) or a PDF.',
            'expense_date.before_or_equal' => 'An expense cannot be in the future.',
        ];
    }
}
