<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\ApplicationLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel Audit log: every super-admin action and sign-in attempt from application_logs, filterable.
 */
final class AuditLogController extends Controller
{
    public function __invoke(Request $request): View
    {
        $filters = $request->validate([
            'module' => ['nullable', 'in:' . implode(',', array_keys(ApplicationLog::ADMIN_MODULES))],
            'action' => ['nullable', 'string', 'max:30'],
            'admin_id' => ['nullable', 'integer'],
            'record_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        // Admin-panel areas only; the same table also holds the client portals' trail.
        $logs = ApplicationLog::query()
            ->with('admin:admin_id,name,email')
            ->whereIn('module_name', array_keys(ApplicationLog::ADMIN_MODULES))
            ->when($filters['module'] ?? null, fn ($q, $module) => $q->where('module_name', $module))
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->when($filters['admin_id'] ?? null, fn ($q, $id) => $q->where('admin_id', $id))
            ->when($filters['record_id'] ?? null, fn ($q, $id) => $q->where('record_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', $from . ' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', $to . ' 23:59:59'))
            ->latest('application_log_id')
            // Next / previous only: a COUNT over the ever-growing trail on every page is the slowest part of the page.
            ->simplePaginate(25)
            ->withQueryString();

        return view('admin.audit-log.index', [
            'logs' => $logs,
            'filters' => $filters,
            'modules' => ApplicationLog::ADMIN_MODULES,
            'admins' => Admin::query()->orderBy('name')->get(['admin_id', 'name']),
        ]);
    }
}
