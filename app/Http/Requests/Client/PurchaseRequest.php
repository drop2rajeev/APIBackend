<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → purchase list filters and the purchase draft (header + up to 200 lines); rates are read only from people who can see money.
 */
final class PurchaseRequest extends FormRequest
{
    private const MONEY = ['numeric', 'min:0', 'max:9999999999', 'decimal:0,2'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'q' => ['nullable', 'string', 'max:50'],
                'status' => ['nullable', Rule::in(['draft', 'received', 'cancelled'])],
                'vendor_id' => ['nullable', 'integer'],
                'warehouse_id' => ['nullable', 'integer'],
                'month' => ['nullable', 'date_format:Y-m'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'store', 'update' => [
                'supplier_party_id' => ['required', 'integer'],
                'warehouse_id' => ['required', 'integer'],
                'supplier_invoice_no' => ['nullable', 'string', 'max:50'],
                'purchase_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'remarks' => ['nullable', 'string', 'max:255'],
                'discount_amount' => ['nullable', ...self::MONEY],
                'other_charges_amount' => ['nullable', ...self::MONEY],
                'items' => ['required', 'array', 'min:1', 'max:200'],
                'items.*.product_id' => ['required', 'integer'],
                'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
                'items.*.unit_price' => ['nullable', ...self::MONEY],
                'items.*.tax_rate' => ['nullable', 'numeric', Rule::in(Product::TAX_RATES)],
                'items.*.batch_number' => ['nullable', 'string', 'max:50'],
                'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one product.',
            'items.*.quantity.gt' => 'Enter a quantity above zero.',
            'purchase_date.before_or_equal' => 'A purchase cannot be dated in the future.',
        ];
    }
}
