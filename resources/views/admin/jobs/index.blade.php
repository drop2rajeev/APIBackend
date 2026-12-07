@extends('admin.layout')

@section('title', 'Queue jobs')
@section('eyebrow', 'Platform')

@section('content')
    @php
        $totals = collect($summary)->reduce(fn ($t, $q) => ['waiting' => $t['waiting'] + $q['waiting'], 'delayed' => $t['delayed'] + $q['delayed'], 'running' => $t['running'] + $q['running']], ['waiting' => 0, 'delayed' => 0, 'running' => 0]);
    @endphp

    <div class="row g-3 mb-4">
        @foreach ([['Waiting', $totals['waiting'], 1], ['Delayed', $totals['delayed'], 5], ['Running', $totals['running'], 2], ['Failed', $failedCount, 3]] as [$label, $value, $tone])
            <div class="col-6 col-xl-3">
                <div class="sa-card sa-stat" style="--sa-accent: var(--sa-c{{ $tone }}); --sa-accent-soft: var(--sa-c{{ $tone }}-soft)">
                    <div class="sa-stat-label">{{ $label }}</div>
                    <div class="sa-stat-value">{{ number_format($value) }}</div>
                    @if ($label === 'Failed')<a class="sa-link small" href="{{ route('admin.jobs.failed') }}">Open failed jobs</a>@endif
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-3 align-items-start">
        <div class="col-lg-4">
            <div class="sa-card p-4">
                <h2 class="sa-card-title mb-2">Queues</h2>
                <a href="{{ route('admin.jobs.index') }}" class="sa-kv text-decoration-none" style="color:inherit"><span class="{{ $queue ? 'sa-muted' : 'fw-semibold' }}">All queues</span><span class="small sa-muted">{{ $totals['waiting'] + $totals['delayed'] + $totals['running'] }} jobs</span></a>
                @forelse ($summary as $name => $counts)
                    <a href="{{ route('admin.jobs.index', ['queue' => $name]) }}" class="sa-kv text-decoration-none" style="color:inherit">
                        <span class="{{ $queue === $name ? 'fw-semibold' : '' }}"><code class="sa-code">{{ $name }}</code></span>
                        <span class="small">{{ $counts['waiting'] }} waiting · {{ $counts['running'] }} running @if ($counts['delayed'])· {{ $counts['delayed'] }} delayed @endif</span>
                    </a>
                @empty
                    <div class="small sa-muted">All queues are empty.</div>
                @endforelse
                <div class="sa-tile mt-3 small">
                    <div class="fw-semibold mb-1">Worker</div>
                    <div class="sa-muted">Jobs only move while a worker runs:</div>
                    <code class="sa-code d-block mt-2 text-wrap">php artisan queue:work --queue=critical,notifications,default,reports,long --timeout=3600</code>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="sa-card">
                <div class="px-4 pt-4 pb-2"><h2 class="sa-card-title">{{ $queue ? "Jobs on \"{$queue}\"" : 'Jobs on all queues' }}</h2></div>
                @error('job')<div class="px-4 small" style="color:var(--sa-danger)">{{ $message }}</div>@enderror
                <div class="sa-table-wrap">
                    <table class="sa-table">
                        <thead><tr><th>#</th><th>Job</th><th>Queue</th><th>State</th><th>Attempts</th><th>Queued</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($pending as $job)
                            @php $state = $job->reserved_at !== null ? 'running' : ($job->available_at > now()->getTimestamp() ? 'delayed' : 'waiting'); @endphp
                            <tr>
                                <td>{{ $job->id }}</td>
                                <td><code class="sa-code">{{ \Illuminate\Support\Str::limit($job->displayName(), 48) }}</code></td>
                                <td class="small">{{ $job->queue }}</td>
                                <td><span class="sa-badge {{ ['running' => 'sa-badge-running', 'delayed' => 'sa-badge-muted', 'waiting' => 'sa-badge-queued'][$state] }}">{{ $state }}</span></td>
                                <td class="small">{{ $job->attempts }}</td>
                                <td class="small text-nowrap">{{ \Illuminate\Support\Carbon::createFromTimestamp($job->created_at, config('app.timezone'))->diffForHumans() }}</td>
                                <td class="text-end">
                                    @if ($state !== 'running')
                                        <form method="POST" action="{{ route('admin.jobs.destroy', $job) }}" onsubmit="return confirm('Delete job #{{ $job->id }}? It will not run.')">@csrf @method('DELETE')<button class="btn sa-btn-ghost sa-btn-danger-ghost sa-btn-sm">Delete</button></form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center sa-muted py-4">No jobs waiting. 🎉</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                @include('admin.partials.pager', ['paginator' => $pending])
            </div>
        </div>
    </div>
@endsection
