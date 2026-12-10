<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → product list filters, scan lookup and the product form; prices include GST, MRP is the ceiling.
 */
final class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $tidy = [];
        foreach (['name', 'sku', 'barcode', 'hsn_code', 'unit', 'q', 'code'] as $field) {
            if (is_string($this->input($field))) {
                $tidy[$field] = preg_replace('/\s+/', ' ', trim($this->input($field)));
            }
        }

        // An empty code box means "no code", never an empty-string code that would clash with the next empty one.
        foreach (['sku', 'barcode', 'hsn_code'] as $field) {
            if (($tidy[$field] ?? null) === '') {
                $tidy[$field] = null;
            }
        }

        $this->merge($tidy);
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'index' => $this->listRules(),
            'lookup' => ['code' => ['required', 'string', 'max:50']],
            'store' => [...$this->formRules(), 'low_stock_quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3']],
            'update' => $this->formRules(),
            default => [],
        };
    }

    private function listRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'stock' => ['nullable', Rule::in(['low', 'out'])],
            'barcode' => ['nullable', Rule::in(['none'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ];
    }

    private function formRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer'],
            'sku' => ['nullable', 'string', 'max:50'],
            'barcode' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9\-]+$/'],
            'hsn_code' => ['nullable', 'string', 'regex:/^\d{4,8}$/'],
            'unit' => ['required', 'string', 'max:10'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2', 'gte:sale_price'],
            'tax_rate' => ['required', 'numeric', Rule::in(Product::TAX_RATES)],
            'track_batch' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'mrp.gte' => 'The selling price cannot be above the MRP.',
            'hsn_code.regex' => 'An HSN code is 4 to 8 digits.',
            'barcode.regex' => 'Use letters, digits and dashes only.',
            'tax_rate.in' => 'Pick a GST rate.',
        ];
    }
}
