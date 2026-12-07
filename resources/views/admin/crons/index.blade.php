@extends('admin.layout')

@section('title', 'Cron jobs')
@section('eyebrow', 'Platform')

@section('content')
    @php
        $f = $editing;
        $showForm = $f || $errors->hasAny(['name', 'command', 'frequency', 'time', 'month_days', 'expression', 'week_days']);
        $cfg = $f?->schedule_config ?? [];
        $frequency = old('frequency', $f?->frequency ?? 'daily');
        $weekDays = array_map('intval', (array) old('week_days', $f && $f->frequency === 'weekly' ? $cfg['days'] : []));
        $statusClass = fn (?string $s) => $s ? 'sa-badge-' . $s : 'sa-badge-muted';
        $duration = fn (?int $ms) => $ms === null ? '—' : ($ms >= 1000 ? round($ms / 1000, 1) . ' s' : $ms . ' ms');
        $stats = [
            ['Registered crons', $crons->count(), 1],
            ['Active', $crons->where('is_active', true)->count(), 4],
            ['Successful runs today', (int) ($todayRuns['success'] ?? 0), 2],
            ['Failed runs today', (int) ($todayRuns['failed'] ?? 0), 3],
        ];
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

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <p class="small sa-muted mb-0">Crons in the registry run on their schedule; any other Artisan command can be run once from "Run a command" below.</p>
        <button type="button" class="btn sa-btn" data-reveal="#cron-form" aria-expanded="{{ $showForm ? 'true' : 'false' }}" @if ($f) hidden @endif>+ Add new cron</button>
    </div>

    <datalist id="artisan-commands">
        @foreach ($commands as $command)<option value="{{ $command['name'] }}">{{ $command['description'] }}</option>@endforeach
    </datalist>

    <div id="cron-form" class="sa-card p-4 mb-4" @unless ($showForm) hidden @endunless>
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h2 class="sa-card-title">{{ $f ? "Edit cron \"{$f->name}\"" : 'New cron' }}</h2>
            @if ($f)<a href="{{ route('admin.crons.index') }}" class="btn sa-btn-ghost sa-btn-sm">Close</a>@else<button type="button" class="btn sa-btn-ghost sa-btn-sm" data-reveal="#cron-form">Close</button>@endif
        </div>
        <form method="POST" action="{{ $f ? route('admin.crons.update', $f) : route('admin.crons.store') }}" novalidate>
            @csrf
            @if ($f) @method('PUT') @endif
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="form-label" for="name">Name</label>
                    <input id="name" name="name" class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $f?->name) }}" placeholder="Nightly cache prune">
                    @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-7">
                    <label class="form-label" for="command">Artisan command</label>
                    <input id="command" name="command" list="artisan-commands" class="form-control @error('command') is-invalid @enderror" value="{{ old('command', $f?->command) }}" placeholder="cache:prune-stale-tags" autocomplete="off">
                    @error('command')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="frequency">Frequency</label>
                    <select id="frequency" name="frequency" class="form-select" data-frequency>
                        @foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Custom (cron expression)'] as $value => $label)
                            <option value="{{ $value }}" @selected($frequency === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3" data-frequency-field="daily weekly monthly">
                    <label class="form-label" for="time">At</label>
                    <input id="time" type="time" name="time" class="form-control @error('time') is-invalid @enderror" value="{{ old('time', $cfg['time'] ?? '02:00') }}">
                    @error('time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5" data-frequency-field="monthly">
                    <label class="form-label" for="month_days">Days of the month</label>
                    <input id="month_days" name="month_days" class="form-control @error('month_days') is-invalid @enderror" value="{{ old('month_days', $f && $f->frequency === 'monthly' ? implode(',', $cfg['days']) : '1') }}" placeholder="1,15">
                    @error('month_days')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5" data-frequency-field="custom">
                    <label class="form-label" for="expression">Cron expression</label>
                    <input id="expression" name="expression" class="form-control @error('expression') is-invalid @enderror" value="{{ old('expression', $cfg['expression'] ?? '*/15 * * * *') }}" placeholder="*/15 * * * *">
                    @error('expression')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">minute hour day-of-month month day-of-week</div>
                </div>
                <div class="col-12" data-frequency-field="weekly">
                    <label class="form-label d-block">Days of the week</label>
                    @foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $i => $day)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="week_days[]" value="{{ $i }}" id="wd{{ $i }}" @checked(in_array($i, $weekDays, true))>
                            <label class="form-check-label small" for="wd{{ $i }}">{{ $day }}</label>
                        </div>
                    @endforeach
                    @error('week_days')<div class="small" style="color:var(--sa-danger)">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    @foreach (['without_overlapping' => ['Skip a tick while the previous run is still going', true], 'run_in_background' => ['Run as a separate process', true], 'is_one_time' => ['Switch off after the first run', false]] as $field => [$label, $default])
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="{{ $field }}" value="1" id="{{ $field }}" @checked(old($field, $f?->{$field} ?? $default))>
                            <label class="form-check-label small" for="{{ $field }}">{{ $label }}</label>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="d-flex gap-2 mt-4">
                <button class="btn sa-btn">{{ $f ? 'Save changes' : 'Register cron' }}</button>
                @if ($f)<a href="{{ route('admin.crons.index') }}" class="btn sa-btn-ghost">Cancel</a>@else<button type="button" class="btn sa-btn-ghost" data-reveal="#cron-form">Cancel</button>@endif
            </div>
        </form>
    </div>

    <div class="sa-card mb-4">
        <form id="bulk-form" method="POST" action="{{ route('admin.crons.bulk-status') }}">@csrf @method('PATCH')</form>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 px-4 pt-4 pb-2">
            <h2 class="sa-card-title">Registered crons</h2>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="small sa-muted me-2">Times are {{ config('app.timezone') }}</span>
                <button form="bulk-form" name="action" value="pause" class="btn sa-btn-ghost sa-btn-sm">Pause selected</button>
                <button form="bulk-form" name="action" value="resume" class="btn sa-btn-ghost sa-btn-sm">Resume selected</button>
                <a href="{{ route('admin.crons.logs') }}" class="btn sa-btn-ghost sa-btn-sm">All cron logs</a>
            </div>
        </div>
        @error('cron_ids')<div class="px-4 small" style="color:var(--sa-danger)">Select at least one cron first.</div>@enderror
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th style="width:1%"></th><th>Cron</th><th>Schedule</th><th>Next run</th><th>Last run</th><th>Runs</th><th></th></tr></thead>
                <tbody>
                @forelse ($crons as $cron)
                    <tr style="{{ $cron->is_active ? '' : 'opacity:.55' }}">
                        <td><input class="form-check-input" type="checkbox" form="bulk-form" name="cron_ids[]" value="{{ $cron->cron_master_id }}" aria-label="Select {{ $cron->name }}"></td>
                        <td>
                            <div class="fw-semibold"><a class="sa-link" style="color:var(--sa-text)" href="{{ route('admin.crons.show', $cron) }}">{{ $cron->name }}</a> @unless ($cron->is_active)<span class="sa-badge sa-badge-muted ms-1">Paused</span>@endunless @if ($cron->is_one_time)<span class="sa-badge sa-badge-muted ms-1">One time</span>@endif</div>
                            <code class="sa-code">{{ $cron->command }}</code>
                        </td>
                        <td><code class="sa-code">{{ $cronService->expression($cron->frequency, $cron->schedule_config ?? []) }}</code><div class="small sa-muted text-capitalize mt-1">{{ $cron->frequency }}</div></td>
                        <td class="small">{{ $cron->is_active ? $cronService->nextRunAt($cron) : '—' }}</td>
                        <td class="small">
                            @if ($cron->last_run_at)
                                <span class="sa-badge {{ $statusClass($cron->last_status) }}">{{ $cron->last_status }}</span>
                                <div class="sa-muted mt-1">{{ $cron->last_run_at->diffForHumans() }} · {{ $duration($cron->last_duration_ms) }}</div>
                            @else
                                <span class="sa-muted">Never</span>
                            @endif
                        </td>
                        <td class="small text-nowrap"><span style="color:var(--sa-success)">{{ $cron->success_count }} ✓</span> · <span style="color:var(--sa-danger)">{{ $cron->failed_count }} ✗</span><div class="sa-muted">avg {{ $duration($cron->avg_duration_ms === null ? null : (int) $cron->avg_duration_ms) }}</div></td>
                        <td class="text-end text-nowrap">
                            <form method="POST" action="{{ route('admin.crons.run', $cron) }}" class="d-inline">@csrf<button class="btn sa-btn sa-btn-sm">Run now</button></form>
                            <a href="{{ route('admin.crons.logs', ['cron_master_id' => $cron->cron_master_id]) }}" class="btn sa-btn-ghost sa-btn-sm">Logs</a>
                            <a href="{{ route('admin.crons.index', ['edit' => $cron->cron_master_id]) }}#cron-form" class="btn sa-btn-ghost sa-btn-sm">Edit</a>
                            <form method="POST" action="{{ route('admin.crons.toggle', $cron) }}" class="d-inline">@csrf<button class="btn sa-btn-ghost sa-btn-sm">{{ $cron->is_active ? 'Pause' : 'Resume' }}</button></form>
                            <form method="POST" action="{{ route('admin.crons.destroy', $cron) }}" class="d-inline" onsubmit="return confirm('Delete cron {{ e($cron->name) }}? Its run history is kept.')">@csrf @method('DELETE')<button class="btn sa-btn-ghost sa-btn-danger-ghost sa-btn-sm">Delete</button></form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center sa-muted py-4">No crons yet. Click "+ Add new cron" to register one.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="row g-3 mb-4 align-items-start">
        <div class="col-lg-7">
            <div class="sa-card p-4">
                <h2 class="sa-card-title mb-1">Run a command</h2>
                <p class="small sa-muted mb-3">Runs any <code class="sa-code">php artisan</code> command once, on a queue worker, in every environment; it does not need to be a registered cron and every run is logged. Shell commands and commands that wipe data or never finish are refused.</p>
                <form method="POST" action="{{ route('admin.crons.run-command') }}" novalidate>
                    @csrf
                    <label class="form-label" for="run-command">Command</label>
                    <input id="run-command" name="run_command" list="artisan-commands" class="form-control @error('run_command', 'run') is-invalid @enderror" value="{{ old('run_command') }}" placeholder="about --only=environment" autocomplete="off">
                    @error('run_command', 'run')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="mb-3"></div>
                    <button class="btn sa-btn w-100">Run now</button>
                </form>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="sa-card p-4">
                <div class="small">
                    <div class="fw-semibold mb-1">Server setup</div>
                    <div class="sa-muted">Crons fire from one server cron entry, and runs need a queue worker:</div>
                    <code class="sa-code d-block mt-2 text-wrap">* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run</code>
                    <code class="sa-code d-block mt-2 text-wrap">php artisan queue:work --queue=critical,notifications,default,reports,long --timeout=3600</code>
                    <div class="sa-muted mt-2">--timeout must exceed your longest command run from here; the default 60 s kills longer runs.</div>
                </div>
            </div>
        </div>
    </div>

    <div class="sa-card">
        <div class="d-flex align-items-center justify-content-between px-4 pt-4 pb-2"><h2 class="sa-card-title">Recent runs</h2><a class="sa-link small" href="{{ route('admin.crons.logs') }}">All cron logs</a></div>
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>#</th><th>Command</th><th>Trigger</th><th>Status</th><th>Started</th><th>Duration</th><th>By</th><th></th></tr></thead>
                <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td><a class="sa-link" href="{{ route('admin.crons.logs.show', $log) }}">{{ $log->cron_log_id }}</a></td>
                        <td><code class="sa-code">{{ \Illuminate\Support\Str::limit($log->command, 48) }}</code>@if ($log->cron)<div class="small sa-muted mt-1">{{ $log->cron->name }}</div>@endif</td>
                        <td class="small text-capitalize">{{ $log->trigger_type }}</td>
                        <td><span class="sa-badge {{ $statusClass($log->status) }}">{{ $log->status }}</span></td>
                        <td class="small text-nowrap">{{ ($log->started_at ?? $log->created_at)?->format('d M, H:i:s') }}</td>
                        <td class="small">{{ $duration($log->duration_ms) }}</td>
                        <td class="small">{{ $log->admin?->name ?? 'Scheduler' }}</td>
                        <td class="text-end">@unless (in_array($log->status, ['queued', 'running'], true))<form method="POST" action="{{ route('admin.crons.logs.rerun', $log) }}" class="d-inline">@csrf<button class="btn sa-btn-ghost sa-btn-sm">Re-run</button></form>@endunless</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center sa-muted py-4">No runs yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
