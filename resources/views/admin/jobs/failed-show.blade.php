@extends('admin.layout')

@section('title', class_basename($job->displayName()))
@section('eyebrow', 'Failed jobs')

@section('content')
    <div class="row g-3 align-items-start">
        <div class="col-lg-4">
            <div class="sa-card p-4">
                <div class="mb-3"><code class="sa-code text-wrap">{{ $job->displayName() }}</code></div>
                <div class="sa-kv"><span class="sa-muted">Queue</span><span class="fw-semibold">{{ $job->queue }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Connection</span><span class="fw-semibold">{{ $job->connection }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Attempts</span><span class="fw-semibold">{{ $attempts }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Failed at</span><span class="fw-semibold">{{ $job->failed_at?->format('d M Y, H:i:s') }}</span></div>
                <div class="sa-kv"><span class="sa-muted">UUID</span><code class="sa-code small">{{ \Illuminate\Support\Str::limit($job->uuid, 13) }}</code></div>
                @error('job')<div class="small mt-3" style="color:var(--sa-danger)">{{ $message }}</div>@enderror
                <form method="POST" action="{{ route('admin.jobs.failed.retry', $job->uuid) }}" class="mt-3">@csrf<button class="btn sa-btn w-100">Retry as it is</button></form>
                <form method="POST" action="{{ route('admin.jobs.failed.destroy', $job->uuid) }}" class="mt-2" onsubmit="return confirm('Delete this failed job?')">@csrf @method('DELETE')<button class="btn sa-btn-ghost sa-btn-danger-ghost w-100">Delete</button></form>
                <a href="{{ route('admin.jobs.failed') }}" class="btn sa-btn-ghost w-100 mt-2">Back to failed jobs</a>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="sa-card p-4 mb-3">
                <h2 class="sa-card-title mb-3">Exception</h2>
                <pre class="sa-output" style="max-height: 18rem">{{ $job->exception }}</pre>
            </div>
            <div class="sa-card p-4">
                <h2 class="sa-card-title mb-1">Payload</h2>
                <p class="small sa-muted mb-3">Fix the data and retry. The job class cannot change, and the payload may not introduce a PHP class the original did not use.</p>
                <form method="POST" action="{{ route('admin.jobs.failed.retry-edited', $job->uuid) }}" novalidate>
                    @csrf
                    <textarea name="payload" rows="14" spellcheck="false" class="form-control font-monospace small">{{ old('payload', $payloadPretty) }}</textarea>
                    <button class="btn sa-btn mt-3">Retry with this payload</button>
                </form>
            </div>
        </div>
    </div>
@endsection
