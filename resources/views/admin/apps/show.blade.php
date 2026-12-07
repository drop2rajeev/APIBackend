@extends('admin.layout')

@section('title', $app->name)
@section('eyebrow', 'Apps (OAuth)')

@section('content')
    @if ($plainSecret ?? null)
        <div class="sa-card p-4 mb-4" style="border-color: var(--sa-c5)">
            <h2 class="sa-card-title mb-1">Client secret — copy it now</h2>
            <p class="small sa-muted mb-2">It is stored hashed and will never be shown again. Lost it? Rotate the secret.</p>
            <code class="sa-code d-block p-2 user-select-all" style="word-break: break-all">{{ $plainSecret }}</code>
        </div>
    @endif
    @error('app')<div class="alert alert-danger mb-4">{{ $message }}</div>@enderror

    <div class="row g-3 align-items-start">
        <div class="col-lg-8">
            <div class="sa-card p-4 mb-3">
                <h2 class="sa-card-title mb-3">Credentials</h2>
                <div class="sa-kv"><span class="sa-muted">Client ID</span><code class="sa-code user-select-all">{{ $app->id }}</code></div>
                <div class="sa-kv"><span class="sa-muted">Client secret</span><span class="fw-semibold">{{ $app->confidential() ? 'Set (hashed)' : 'None — public app' }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Grant types</span><code class="sa-code">{{ implode(', ', (array) $app->grant_types) }}</code></div>
                <div class="sa-kv"><span class="sa-muted">Token URL</span><code class="sa-code">POST {{ url('oauth/token') }}</code></div>
            </div>
            <div class="sa-card p-4">
                <form method="POST" action="{{ route('admin.apps.update', $app->id) }}" novalidate>
                    @csrf @method('PUT')
                    <label class="form-label" for="name">Name</label>
                    <input id="name" name="name" maxlength="100" class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $app->name) }}">
                    @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn sa-btn">Save</button>
                        <a href="{{ route('admin.apps.index') }}" class="btn sa-btn-ghost">Back</a>
                    </div>
                </form>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="sa-card p-4">
                <h2 class="sa-card-title mb-2">Status</h2>
                <div class="sa-kv"><span class="sa-muted">State</span><span class="sa-badge {{ $app->revoked ? 'sa-badge-failed' : 'sa-badge-success' }}">{{ $app->revoked ? 'Revoked' : 'Active' }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Live sessions</span><span class="fw-semibold">{{ $usage['sessions'] ?? 0 }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Users</span><span class="fw-semibold">{{ $usage['users'] ?? 0 }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Devices</span><span class="fw-semibold">{{ $usage['devices'] ?? 0 }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Created</span><span class="fw-semibold">{{ $app->created_at?->format('d M Y, H:i') }}</span></div>
                @if ($app->confidential())
                    <form method="POST" action="{{ route('admin.apps.rotate', $app->id) }}" class="mt-3" onsubmit="return confirm('Issue a new secret? The current one stops working immediately.')">@csrf<button class="btn sa-btn-ghost w-100">Rotate secret</button></form>
                @endif
                @if ($app->revoked)
                    <form method="POST" action="{{ route('admin.apps.restore', $app->id) }}" class="mt-2">@csrf<button class="btn sa-btn w-100">Restore app</button></form>
                @else
                    <form method="POST" action="{{ route('admin.apps.revoke', $app->id) }}" class="mt-2" onsubmit="return confirm('Revoke {{ e($app->name) }}? Every user of this app is signed out.')">@csrf<button class="btn sa-btn-ghost sa-btn-danger-ghost w-100">Revoke app</button></form>
                @endif
            </div>
        </div>
    </div>
@endsection
