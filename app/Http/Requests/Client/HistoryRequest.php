<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\ModuleLog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → a module's History tab filters; actions only from ModuleLog::MODULES.
 */
final class HistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $actionsPerModule = array_map(
            static fn (array $module): array => array_keys($module['actions']),
            ModuleLog::MODULES,
        );
        $actions = array_unique(array_merge(...array_values($actionsPerModule)));

        return [
            'action' => ['nullable', 'string', Rule::in($actions)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
