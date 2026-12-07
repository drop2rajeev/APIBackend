@extends('admin.layout')

@section('title', 'Run #' . $log->cron_log_id)
@section('eyebrow', 'Cron jobs')

@section('head')
    {{-- Refreshes until the worker finishes; no JS polling. --}}
    @if (in_array($log->status, ['queued', 'running'], true))<meta http-equiv="refresh" content="3">@endif
@endsection

@section('content')
    @php
        $duration = $log->duration_ms === null ? '—' : ($log->duration_ms >= 1000 ? round($log->duration_ms / 1000, 2) . ' s' : $log->duration_ms . ' ms');
        $facts = [
            'Status' => '<span class="sa-badge sa-badge-' . e($log->status) . '">' . e($log->status) . '</span>',
            'Cron' => e($log->cron?->name ?? 'Ad-hoc command'),
            'Trigger' => e(ucfirst($log->trigger_type)) . ' · ' . e($log->admin?->name ?? 'Scheduler'),
            'Queued' => e($log->created_at?->format('d M Y, H:i:s')),
            'Started' => e($log->started_at?->format('d M Y, H:i:s') ?? '—'),
            'Finished' => e($log->finished_at?->format('d M Y, H:i:s') ?? '—'),
            'Duration' => e($duration),
            'Peak memory' => $log->memory_mb === null ? '—' : e($log->memory_mb) . ' MB',
            'Process id' => $log->pid ? e($log->pid) : '—',
        ];
    @endphp
    <div class="row g-3">
        <div class="col-lg-4">
            <div class="sa-card p-4">
                <div class="mb-3"><code class="sa-code text-wrap">{{ $log->command }}</code></div>
                @foreach ($facts as $label => $value)
                    <div class="sa-kv"><span class="sa-muted">{{ $label }}</span><span class="fw-semibold">{!! $value !!}</span></div>
                @endforeach
                @if (in_array($log->status, ['queued', 'running'], true) && ($log->status === 'queued' || $log->pid))
                    <form method="POST" action="{{ route('admin.crons.logs.stop', $log) }}" class="mt-3" onsubmit="return confirm('Stop run #{{ $log->cron_log_id }}?')">@csrf<button class="btn sa-btn-ghost sa-btn-danger-ghost w-100">{{ $log->status === 'queued' ? 'Cancel run' : 'Stop run' }}</button></form>
                @endif
                @unless (in_array($log->status, ['queued', 'running'], true))
                    <form method="POST" action="{{ route('admin.crons.logs.rerun', $log) }}" class="mt-3">@csrf<button class="btn sa-btn w-100">Re-run this command</button></form>
                @endunless
                @error('run_command', 'run')<div class="small mt-2" style="color:var(--sa-danger)">{{ $message }}</div>@enderror
                @error('stop')<div class="small mt-2" style="color:var(--sa-danger)">{{ $message }}</div>@enderror
                <a href="{{ route('admin.crons.logs') }}" class="btn sa-btn-ghost w-100 mt-2">All cron logs</a>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="sa-card p-4 h-100">
                <h2 class="sa-card-title mb-3">Output</h2>
                @if ($log->error_text)<div class="alert sa-alert mb-3" style="background:rgba(220,38,38,.1);color:var(--sa-danger)">{{ $log->error_text }}</div>@endif
                @if (in_array($log->status, ['queued', 'running'], true))
                    <p class="sa-muted small">{{ $log->status === 'queued' ? 'Waiting for a queue worker…' : 'Running…' }} This page refreshes every 3 seconds.</p>
                @endif
                <pre class="sa-output">{{ $log->output ?? ($log->status === 'success' ? '(no output)' : '') }}</pre>
            </div>
        </div>
    </div>
@endsection
