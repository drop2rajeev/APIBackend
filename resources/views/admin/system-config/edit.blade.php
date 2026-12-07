@extends('admin.layout')

@section('title', $config->config_key)
@section('eyebrow', 'System Config')

@section('content')
    <div class="row g-3 align-items-start">
        <div class="col-lg-8">
            <div class="sa-card p-4">
                <form method="POST" action="{{ route('admin.system-config.update', $config) }}" novalidate>
                    @csrf @method('PUT')
                    <label class="form-label" for="description">Description</label>
                    <input id="description" name="description" class="form-control mb-3" value="{{ old('description', $config->description) }}">
                    <label class="form-label" for="config_value">Value (JSON)</label>
                    <textarea id="config_value" name="config_value" rows="18" spellcheck="false" class="form-control font-monospace small @error('config_value') is-invalid @enderror">{{ old('config_value', json_encode($config->config_value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) }}</textarea>
                    @error('config_value')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button class="btn sa-btn">Save</button>
                        <a href="{{ route('admin.system-config.index') }}" class="btn sa-btn-ghost">Back</a>
                    </div>
                </form>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="sa-card p-4 mb-3">
                <h2 class="sa-card-title mb-2">Details</h2>
                <div class="sa-kv"><span class="sa-muted">Type</span><span class="fw-semibold">{{ $config->is_system ? 'System (used by the app)' : 'Custom' }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Created</span><span class="fw-semibold">{{ $config->created_at?->format('d M Y, H:i') }}</span></div>
                <div class="sa-kv"><span class="sa-muted">Updated</span><span class="fw-semibold">{{ $config->updated_at?->format('d M Y, H:i') }}</span></div>
                <a href="{{ route('admin.audit-log', ['module' => 'system_config', 'record_id' => $config->config_id]) }}" class="btn sa-btn-ghost w-100 mt-3">Audit trail</a>
                <form method="POST" action="{{ route('admin.system-config.refresh', $config) }}" class="mt-2">@csrf<button class="btn sa-btn-ghost w-100">Refresh cache from DB</button></form>
                @unless ($config->is_system)
                    <form method="POST" action="{{ route('admin.system-config.destroy', $config) }}" class="mt-2" onsubmit="return confirm('Delete {{ $config->config_key }}?')">@csrf @method('DELETE')<button class="btn sa-btn-ghost sa-btn-danger-ghost w-100">Delete config</button></form>
                @endunless
            </div>
            <div class="sa-card p-4">
                <h2 class="sa-card-title mb-1">Secrets (env)</h2>
                <p class="small sa-muted">Kept out of the database; set them in <code class="sa-code">.env</code>. Values are never shown here.</p>
                @forelse ($secrets as $name => $isSet)
                    <div class="sa-kv"><code class="sa-code">{{ $name }}</code><span class="sa-badge {{ $isSet ? 'sa-badge-success' : 'sa-badge-muted' }}">{{ $isSet ? 'Set' : 'Not set' }}</span></div>
                @empty
                    <div class="small sa-muted">This config has no secrets.</div>
                @endforelse
            </div>
        </div>
    </div>
@endsection
