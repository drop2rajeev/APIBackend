@extends('admin.layout')

@section('title', 'Failed jobs')
@section('eyebrow', 'Queue jobs')

@section('content')
    <div class="row g-3 mb-4">
        @foreach ([['Failed jobs', $total, 3], ['Last 24 hours', $last24h, 5], ['Matching filters', $matching, 1]] as [$label, $value, $tone])
            <div class="col-md-4">
                <div class="sa-card sa-stat" style="--sa-accent: var(--sa-c{{ $tone }}); --sa-accent-soft: var(--sa-c{{ $tone }}-soft)">
                    <div class="sa-stat-label">{{ $label }}</div>
                    <div class="sa-stat-value">{{ number_format($value) }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="sa-card mb-3 p-3">
        <form method="GET" action="{{ route('admin.jobs.failed') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="f-queue">Queue</label>
                <select id="f-queue" name="queue" class="form-select"><option value="">All</option>@foreach ($queues as $q)<option @selected(($filters['queue'] ?? '') === $q)>{{ $q }}</option>@endforeach</select>
            </div>
            <div class="col-md-3"><label class="form-label small" for="f-job">Job class</label><input id="f-job" name="job" class="form-control" value="{{ $filters['job'] ?? '' }}" placeholder="SendInvoiceMail"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-from">From</label><input id="f-from" type="date" name="from" class="form-control" value="{{ $filters['from'] ?? '' }}"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f-to">To</label><input id="f-to" type="date" name="to" class="form-control" value="{{ $filters['to'] ?? '' }}"></div>
            <div class="col-md-2 d-flex gap-2"><button class="btn sa-btn flex-fill">Filter</button><a href="{{ route('admin.jobs.failed') }}" class="btn sa-btn-ghost">Reset</a></div>
        </form>
    </div>

    <div class="sa-card">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 px-4 pt-4 pb-2">
            <h2 class="sa-card-title">Failed jobs</h2>
            @if ($total)
                <div class="d-flex gap-2">
                    <form method="POST" action="{{ route('admin.jobs.failed.retry-all') }}" onsubmit="return confirm('Retry all {{ $total }} failed jobs?')">@csrf<button class="btn sa-btn sa-btn-sm">Retry all</button></form>
                    <form method="POST" action="{{ route('admin.jobs.failed.flush') }}" onsubmit="return confirm('Delete all {{ $total }} failed jobs? This cannot be undone.')">@csrf<button class="btn sa-btn-ghost sa-btn-danger-ghost sa-btn-sm">Delete all</button></form>
                </div>
            @endif
        </div>
        @error('job')<div class="px-4 small" style="color:var(--sa-danger)">{{ $message }}</div>@enderror
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>Job</th><th>Queue</th><th>Error</th><th>Failed</th><th></th></tr></thead>
                <tbody>
                @forelse ($failedJobs as $job)
                    <tr>
                        <td><a class="sa-link" href="{{ route('admin.jobs.failed.show', $job->uuid) }}"><code class="sa-code">{{ \Illuminate\Support\Str::limit($job->displayName(), 44) }}</code></a></td>
                        <td class="small">{{ $job->queue }}</td>
                        <td class="small" style="max-width: 26rem; color: var(--sa-danger)">{{ \Illuminate\Support\Str::limit($job->exceptionSummary(), 110) }}</td>
                        <td class="small text-nowrap">{{ $job->failed_at?->diffForHumans() }}</td>
                        <td class="text-end text-nowrap">
                            <form method="POST" action="{{ route('admin.jobs.failed.retry', $job->uuid) }}" class="d-inline">@csrf<button class="btn sa-btn sa-btn-sm">Retry</button></form>
                            <a href="{{ route('admin.jobs.failed.show', $job->uuid) }}" class="btn sa-btn-ghost sa-btn-sm">View</a>
                            <form method="POST" action="{{ route('admin.jobs.failed.destroy', $job->uuid) }}" class="d-inline" onsubmit="return confirm('Delete this failed job?')">@csrf @method('DELETE')<button class="btn sa-btn-ghost sa-btn-danger-ghost sa-btn-sm">Delete</button></form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center sa-muted py-4">No failed jobs.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pager', ['paginator' => $failedJobs])
    </div>
@endsection
