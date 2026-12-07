@extends('admin.layout')

@section('title', 'Audit log')
@section('eyebrow', 'Platform')

@section('content')
    @php
        $tone = fn (string $action) => match (true) {
            str_contains($action, 'failed'), str_contains($action, 'deleted'), str_contains($action, 'revoked'), $action === 'flushed_all', $action === 'switched_on' => 'sa-badge-failed',
            str_contains($action, 'created'), $action === 'login', str_contains($action, 'restored'), str_contains($action, 'resumed'), $action === 'switched_off' => 'sa-badge-success',
            default => 'sa-badge-muted',
        };
    @endphp

    <div class="sa-card mb-3 p-3">
        <form method="GET" action="{{ route('admin.audit-log') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="f-module">Area</label>
                <select id="f-module" name="module" class="form-select">
                    <option value="">All</option>
                    @foreach ($modules as $value => $label)<option value="{{ $value }}" @selected(($filters['module'] ?? '') === $value)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-action">Action</label><input id="f-action" name="action" class="form-control" value="{{ $filters['action'] ?? '' }}" placeholder="e.g. updated"></div>
            <div class="col-6 col-md-2">
                <label class="form-label small" for="f-admin">Admin</label>
                <select id="f-admin" name="admin_id" class="form-select">
                    <option value="">All</option>
                    @foreach ($admins as $admin)<option value="{{ $admin->admin_id }}" @selected(($filters['admin_id'] ?? null) == $admin->admin_id)>{{ $admin->name }}</option>@endforeach
                </select>
            </div>
            <div class="col-6 col-md-1"><label class="form-label small" for="f-record">Record #</label><input id="f-record" name="record_id" type="number" min="1" class="form-control" value="{{ $filters['record_id'] ?? '' }}"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-from">From</label><input id="f-from" type="date" name="from" class="form-control" value="{{ $filters['from'] ?? '' }}"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-to">To</label><input id="f-to" type="date" name="to" class="form-control" value="{{ $filters['to'] ?? '' }}"></div>
            <div class="col-12 d-flex gap-2 justify-content-end"><a href="{{ route('admin.audit-log') }}" class="btn sa-btn-ghost">Reset</a><button class="btn sa-btn">Filter</button></div>
        </form>
    </div>

    <div class="sa-card">
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>#</th><th>When</th><th>Admin</th><th>Area</th><th>Action</th><th>Record</th><th>Details</th><th>IP</th></tr></thead>
                <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td class="small">{{ $log->application_log_id }}</td>
                        <td class="small text-nowrap">{{ $log->created_at?->format('d M Y, H:i:s') }}</td>
                        <td class="small">{{ $log->admin?->name ?? '—' }}@if ($log->admin)<div class="sa-muted">{{ $log->admin->email }}</div>@endif</td>
                        <td class="small">{{ $modules[$log->module_name] ?? $log->module_name }}</td>
                        <td><span class="sa-badge {{ $tone($log->action) }}">{{ str_replace('_', ' ', $log->action) }}</span></td>
                        <td class="small">{{ $log->record_id ?? '—' }}</td>
                        <td style="max-width: 28rem">
                            @php
                                $changes = $log->changed_values['changes'] ?? null;
                                $context = \Illuminate\Support\Arr::except((array) $log->changed_values, 'changes');
                                $show = fn ($v) => $v === null ? '—' : (is_string($v) ? '"' . $v . '"' : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                            @endphp
                            @if (is_array($changes))
                                @if ($context !== [])<div class="small sa-muted mb-1">{{ collect($context)->map(fn ($v, $k) => $k . ': ' . (is_scalar($v) ? $v : json_encode($v)))->implode(' · ') }}</div>@endif
                                @forelse ($changes as $path => $change)
                                    <div class="small text-break"><code class="sa-code">{{ $path }}</code> <span style="color: var(--sa-danger)">{{ $show($change['old'] ?? null) }}</span> → <span style="color: var(--sa-success)">{{ $show($change['new'] ?? null) }}</span></div>
                                @empty
                                    <span class="sa-muted small">Saved without changes</span>
                                @endforelse
                            @elseif ($log->changed_values)
                                <details>
                                    <summary class="small sa-link" style="cursor:pointer">{{ \Illuminate\Support\Str::limit(json_encode($log->changed_values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 70) }}</summary>
                                    <pre class="sa-output mt-2 small">{{ json_encode($log->changed_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                                </details>
                            @else
                                <span class="sa-muted small">—</span>
                            @endif
                        </td>
                        <td class="small text-nowrap">{{ $log->ip_address ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center sa-muted py-4">No audit entries match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pager', ['paginator' => $logs])
    </div>
@endsection
