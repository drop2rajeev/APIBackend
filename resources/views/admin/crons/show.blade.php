@extends('admin.layout')

@section('title', $cron->name)
@section('eyebrow', 'Cron jobs')

@section('content')
    @error('run_command', 'run')<div class="alert sa-alert mb-4" style="background:rgba(220,38,38,.1);color:var(--sa-danger)">{{ $message }}</div>@enderror
    @php
        $statusClass = fn (?string $s) => $s ? 'sa-badge-' . $s : 'sa-badge-muted';
        $duration = fn ($ms) => $ms === null ? '—' : ((int) $ms >= 1000 ? round($ms / 1000, 1) . ' s' : (int) $ms . ' ms');
        $finished = $cron->success_count + $cron->failed_count;
        $rate = $finished > 0 ? round($cron->success_count / $finished * 100, 1) . '%' : '—';
        $stats = [['Total runs', number_format($cron->total_runs), 1], ['Success rate', $rate, 4], ['Average duration', $duration($cron->avg_duration_ms), 2], ['Last duration', $duration($cron->last_duration_ms), 5]];
    @endphp

    <div class="row g-3 mb-4">
        @foreach ($stats as [$label, $value, $tone])
            <div class="col-6 col-xl-3">
                <div class="sa-card sa-stat" style="--sa-accent: var(--sa-c{{ $tone }}); --sa-accent-soft: var(--sa-c{{ $tone }}-soft)">
                    <div class="sa-stat-label">{{ $label }}</div>
                    <div class="sa-stat-value">{{ $value }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-3 mb-4 align-items-start">
        <div class="col-lg-5">
            <div class="sa-card p-4">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h2 class="sa-card-title">Schedule</h2>
                    <span class="sa-badge {{ $cron->is_active ? 'sa-badge-success' : 'sa-badge-muted' }}">{{ $cron->is_active ? 'Active' : 'Paused' }}</span>
                </div>
                <div class="sa-kv"><span class="sa-muted">Command</span><code class="sa-code">{{ $cron->command }}</code></div>
                <div class="sa-kv"><span class="sa-muted">Expression</span><code class="sa-code">{{ $cronService->expression($cron->frequency, $cron->schedule_config ?? []) }}</code></div>
                <div class="sa-kv"><span class="sa-muted">Frequency</span><span class="fw-semibold text-capitalize">{{ $cron->frequency }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Options</span><span class="small text-end">{{ collect(['Skip overlap' => $cron->without_overlapping, 'Background' => $cron->run_in_background, 'One time' => $cron->is_one_time])->filter()->keys()->implode(' · ') ?: '—' }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Runs</span><span class="small">@foreach (['success', 'failed', 'stopped'] as $s)<span class="sa-badge {{ $statusClass($s) }} ms-1">{{ (int) ($statusCounts[$s] ?? 0) }} {{ $s }}</span>@endforeach</span></div>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <form method="POST" action="{{ route('admin.crons.run', $cron) }}">@csrf<button class="btn sa-btn sa-btn-sm">Run now</button></form>
                    <a href="{{ route('admin.crons.index', ['edit' => $cron->cron_master_id]) }}#cron-form" class="btn sa-btn-ghost sa-btn-sm">Edit</a>
                    <form method="POST" action="{{ route('admin.crons.toggle', $cron) }}">@csrf<button class="btn sa-btn-ghost sa-btn-sm">{{ $cron->is_active ? 'Pause' : 'Resume' }}</button></form>
                    <a href="{{ route('admin.audit-log', ['module' => 'cron', 'record_id' => $cron->cron_master_id]) }}" class="btn sa-btn-ghost sa-btn-sm">Audit trail</a>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="sa-card p-4">
                <h2 class="sa-card-title mb-2">Next runs</h2>
                @forelse ($cron->is_active ? $cronService->nextRunDates($cron) : [] as $date)
                    <div class="sa-kv"><span>{{ $date }}</span><span class="sa-muted small">{{ config('app.timezone') }}</span></div>
                @empty
                    <div class="small sa-muted">{{ $cron->is_active ? 'No valid schedule.' : 'Paused — no upcoming runs.' }}</div>
                @endforelse
            </div>
        </div>
    </div>

    <div class="sa-card">
        <div class="d-flex align-items-center justify-content-between px-4 pt-4 pb-2">
            <h2 class="sa-card-title">Run history</h2>
            <a class="sa-link small" href="{{ route('admin.crons.logs', ['cron_master_id' => $cron->cron_master_id]) }}">Open in cron logs</a>
        </div>
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>#</th><th>Trigger</th><th>Status</th><th>Started</th><th>Duration</th><th>By</th><th></th></tr></thead>
                <tbody>
                @forelse ($runs as $log)
                    <tr>
                        <td><a class="sa-link" href="{{ route('admin.crons.logs.show', $log) }}">{{ $log->cron_log_id }}</a></td>
                        <td class="small text-capitalize">{{ $log->trigger_type }}</td>
                        <td><span class="sa-badge {{ $statusClass($log->status) }}">{{ $log->status }}</span></td>
                        <td class="small">{{ ($log->started_at ?? $log->created_at)?->format('d M Y, H:i:s') }}</td>
                        <td class="small">{{ $duration($log->duration_ms) }}</td>
                        <td class="small">{{ $log->admin?->name ?? 'Scheduler' }}</td>
                        <td class="text-end">@unless (in_array($log->status, ['queued', 'running'], true))<form method="POST" action="{{ route('admin.crons.logs.rerun', $log) }}" class="d-inline">@csrf<button class="btn sa-btn-ghost sa-btn-sm">Re-run</button></form>@endunless</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center sa-muted py-4">This cron has not run yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pager', ['paginator' => $runs])
    </div>
@endsection
