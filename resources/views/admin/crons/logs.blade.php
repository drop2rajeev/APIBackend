@extends('admin.layout')

@section('title', 'Cron logs')
@section('eyebrow', 'Cron jobs')

@section('content')
    @error('run_command', 'run')<div class="alert sa-alert mb-4" style="background:rgba(220,38,38,.1);color:var(--sa-danger)">{{ $message }}</div>@enderror
    @php
        $statusClass = fn (?string $s) => $s ? 'sa-badge-' . $s : 'sa-badge-muted';
        $duration = fn (?int $ms) => $ms === null ? '—' : ($ms >= 1000 ? round($ms / 1000, 1) . ' s' : $ms . ' ms');
    @endphp

    @php $selectedCron = ($filters['cron_master_id'] ?? 0) > 0 ? $crons->firstWhere('cron_master_id', (int) $filters['cron_master_id']) : null; @endphp
    <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="{{ route('admin.crons.logs') }}" class="btn {{ $view === 'all' && ! $selectedCron ? 'sa-btn' : 'sa-btn-ghost' }}">All runs</a>
        <a href="{{ route('admin.crons.logs', ['view' => 'master']) }}" class="btn {{ $view === 'master' || $selectedCron ? 'sa-btn' : 'sa-btn-ghost' }}">By cron</a>
    </div>

    @if ($view === 'master')
        <div class="sa-card">
            <div class="px-4 pt-4 pb-2"><h2 class="sa-card-title">Registered crons</h2><div class="small sa-muted">Open a cron to see only its runs.</div></div>
            <div class="sa-table-wrap">
                <table class="sa-table">
                    <thead><tr><th>Cron</th><th>Runs</th><th>Success</th><th>Failed</th><th>Avg</th><th>Last run</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($crons as $cron)
                        <tr style="{{ $cron->is_active && ! $cron->trashed() ? '' : 'opacity:.6' }}">
                            <td>
                                <div class="fw-semibold">{{ $cron->name }} @if ($cron->trashed())<span class="sa-badge sa-badge-muted ms-1">Deleted</span>@elseif (! $cron->is_active)<span class="sa-badge sa-badge-muted ms-1">Paused</span>@endif</div>
                                <code class="sa-code">{{ $cron->command }}</code>
                            </td>
                            <td>{{ number_format($cron->total_runs) }}</td>
                            <td style="color:var(--sa-success)">{{ number_format($cron->success_count) }}</td>
                            <td style="color:var(--sa-danger)">{{ number_format($cron->failed_count) }}</td>
                            <td class="small">{{ $duration($cron->avg_duration_ms === null ? null : (int) $cron->avg_duration_ms) }}</td>
                            <td class="small">
                                @if ($cron->last_run_at)<span class="sa-badge {{ $statusClass($cron->last_status) }}">{{ $cron->last_status }}</span><div class="sa-muted mt-1">{{ $cron->last_run_at->diffForHumans() }}</div>@else<span class="sa-muted">Never</span>@endif
                            </td>
                            <td class="text-end"><a href="{{ route('admin.crons.logs', ['cron_master_id' => $cron->cron_master_id]) }}" class="btn sa-btn sa-btn-sm">View logs</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center sa-muted py-4">No crons registered yet.</td></tr>
                    @endforelse
                    <tr>
                        <td><div class="fw-semibold">Ad-hoc commands</div><div class="small sa-muted">Run once from "Run a command", not registered as a cron</div></td>
                        <td>{{ number_format($adhocCount) }}</td><td colspan="4"></td>
                        <td class="text-end"><a href="{{ route('admin.crons.logs', ['cron_master_id' => -1]) }}" class="btn sa-btn-ghost sa-btn-sm">View logs</a></td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>
    @else
    @if ($selectedCron)
        <div class="sa-card p-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div><span class="sa-muted small">Logs of</span> <span class="fw-semibold">{{ $selectedCron->name }}</span> <code class="sa-code ms-1">{{ $selectedCron->command }}</code></div>
            <div class="d-flex gap-2">
                @unless ($selectedCron->trashed())
                    <form method="POST" action="{{ route('admin.crons.run', $selectedCron->cron_master_id) }}">@csrf<button class="btn sa-btn sa-btn-sm">Run now</button></form>
                    <a href="{{ route('admin.crons.show', $selectedCron->cron_master_id) }}" class="btn sa-btn-ghost sa-btn-sm">Cron detail</a>
                @endunless
                <a href="{{ route('admin.crons.logs', ['view' => 'master']) }}" class="btn sa-btn-ghost sa-btn-sm">All crons</a>
            </div>
        </div>
    @endif

    <div class="row g-3 mb-4">
        @foreach (['success' => [4, 'Success'], 'failed' => [3, 'Failed'], 'running' => [5, 'Running'], 'queued' => [2, 'Queued'], 'stopped' => [6, 'Stopped']] as $status => [$tone, $label])
            <div class="col-6 col-md">
                <div class="sa-card sa-stat" style="--sa-accent: var(--sa-c{{ $tone }}); --sa-accent-soft: var(--sa-c{{ $tone }}-soft)">
                    <div class="sa-stat-label">{{ $label }}</div>
                    <div class="sa-stat-value">{{ number_format((int) ($statusCounts[$status] ?? 0)) }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="sa-card mb-3 p-3">
        <form method="GET" action="{{ route('admin.crons.logs') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="f-cron">Cron</label>
                <select id="f-cron" name="cron_master_id" class="form-select">
                    <option value="">All</option>
                    <option value="-1" @selected(($filters['cron_master_id'] ?? null) == -1)>Ad-hoc commands</option>
                    @foreach ($crons as $cron)<option value="{{ $cron->cron_master_id }}" @selected(($filters['cron_master_id'] ?? null) == $cron->cron_master_id)>{{ $cron->name }}</option>@endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small" for="f-status">Status</label>
                <select id="f-status" name="status" class="form-select">
                    <option value="">All</option>
                    @foreach (['success', 'failed', 'running', 'queued', 'stopped'] as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ ucfirst($s) }}</option>@endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small" for="f-trigger">Trigger</label>
                <select id="f-trigger" name="trigger_type" class="form-select">
                    <option value="">All</option>
                    @foreach (['schedule' => 'Scheduler', 'manual' => 'Manual'] as $value => $label)<option value="{{ $value }}" @selected(($filters['trigger_type'] ?? '') === $value)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-from">From</label><input id="f-from" type="date" name="from" class="form-control" value="{{ $filters['from'] ?? '' }}"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-to">To</label><input id="f-to" type="date" name="to" class="form-control" value="{{ $filters['to'] ?? '' }}"></div>
            <div class="col-md-9"><input name="command" class="form-control" value="{{ $filters['command'] ?? '' }}" placeholder="Search command…"></div>
            <div class="col-md-3 d-flex gap-2"><button class="btn sa-btn flex-fill">Filter</button><a href="{{ route('admin.crons.logs') }}" class="btn sa-btn-ghost">Reset</a></div>
        </form>
    </div>

    <div class="sa-card">
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>#</th><th>Command</th><th>Trigger</th><th>Status</th><th>Started</th><th>Duration</th><th>Memory</th><th>By</th><th></th></tr></thead>
                <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td><a class="sa-link" href="{{ route('admin.crons.logs.show', $log) }}">{{ $log->cron_log_id }}</a></td>
                        <td><code class="sa-code">{{ \Illuminate\Support\Str::limit($log->command, 50) }}</code>@if ($log->cron)<div class="small mt-1"><a class="sa-link" href="{{ route('admin.crons.show', $log->cron_master_id) }}">{{ $log->cron->name }}</a></div>@endif</td>
                        <td class="small text-capitalize">{{ $log->trigger_type }}</td>
                        <td><span class="sa-badge {{ $statusClass($log->status) }}">{{ $log->status }}</span></td>
                        <td class="small text-nowrap">{{ ($log->started_at ?? $log->created_at)?->format('d M Y, H:i:s') }}</td>
                        <td class="small">{{ $duration($log->duration_ms) }}</td>
                        <td class="small">{{ $log->memory_mb ? $log->memory_mb . ' MB' : '—' }}</td>
                        <td class="small">{{ $log->admin?->name ?? 'Scheduler' }}</td>
                        <td class="text-end">@unless (in_array($log->status, ['queued', 'running'], true))<form method="POST" action="{{ route('admin.crons.logs.rerun', $log) }}" class="d-inline">@csrf<button class="btn sa-btn-ghost sa-btn-sm">Re-run</button></form>@endunless</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-center sa-muted py-4">No runs match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pager', ['paginator' => $logs])
    </div>
    @endif
@endsection
