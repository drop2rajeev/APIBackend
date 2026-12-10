<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ApplicationLog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Admin panel → Audit log filters; areas and actions only from ApplicationLog::ADMIN_MODULES.
 */
final class AuditLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $actionsPerModule = array_map(
            static fn (array $module): array => array_keys($module['actions']),
            ApplicationLog::ADMIN_MODULES,
        );
        $actions = array_merge(...array_values($actionsPerModule));

        return [
            'module_name' => ['nullable', 'string', Rule::in(array_keys(ApplicationLog::ADMIN_MODULES))],
            'action' => ['nullable', 'string', Rule::in(array_unique($actions))],
            'admin_id' => ['nullable', 'integer', 'min:1'],
            'record_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
