<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\StockMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → stock list and ledger filters, opening stock, adjustments and the low-stock level; quantities up to 3 decimals.
 */
final class StockRequest extends FormRequest
{
    private const QUANTITY = ['numeric', 'max:999999999', 'min:-999999999', 'decimal:0,3'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => [
                'q' => ['nullable', 'string', 'max:100'],
                'warehouse_id' => ['nullable', 'integer'],
                'category_id' => ['nullable', 'integer'],
                'state' => ['nullable', Rule::in(['low', 'out'])],
                'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            ],
            'movements' => [
                'product_id' => ['nullable', 'integer'],
                'warehouse_id' => ['nullable', 'integer'],
                'movement_type' => ['nullable', Rule::in(array_keys(StockMovement::TYPES))],
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'before_id' => ['nullable', 'integer', 'min:1'],
            ],
            'opening' => [
                'product_id' => ['required', 'integer'],
                'warehouse_id' => ['required', 'integer'],
                'quantity' => ['required', ...self::QUANTITY, 'gt:0'],
                'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
                'batch_number' => ['nullable', 'string', 'max:50'],
                'expiry_date' => ['nullable', 'date_format:Y-m-d'],
                'mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
                'remarks' => ['nullable', 'string', 'max:200'],
            ],
            'adjust' => [
                'product_id' => ['required', 'integer'],
                'warehouse_id' => ['required', 'integer'],
                'product_batch_id' => ['nullable', 'integer'],
                'quantity' => ['required', ...self::QUANTITY, 'not_in:0'],
                'reason' => ['required', Rule::in(array_keys(StockMovement::ADJUSTMENT_REASONS))],
                'remarks' => ['nullable', 'string', 'max:200'],
            ],
            'setLowStockLevel' => [
                'low_stock_quantity' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'quantity.not_in' => 'Enter how many to add (+) or remove (−).',
            'quantity.gt' => 'Enter a quantity above zero.',
        ];
    }
}
