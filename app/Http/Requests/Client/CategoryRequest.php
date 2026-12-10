<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → a product category's name; spaces are tidied before the unique check.
 */
final class CategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => preg_replace('/\s+/', ' ', trim($this->input('name')))]);
        }
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'store', 'update' => ['name' => ['required', 'string', 'max:100']],
            default => [],
        };
    }
}
