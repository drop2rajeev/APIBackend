@extends('admin.layout')

@section('title', 'System Config')
@section('eyebrow', 'Platform')

@section('content')
    @php $formHasErrors = $errors->hasAny(['config_key', 'config_value', 'description']); @endphp

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <p class="small sa-muted mb-0">Application settings stored in the database, cached for 24 h; every save applies on the next request.</p>
        <button type="button" class="btn sa-btn" data-reveal="#new-config" aria-expanded="{{ $formHasErrors ? 'true' : 'false' }}">+ New config</button>
    </div>

    <div id="new-config" class="sa-card p-4 mb-4" @unless ($formHasErrors) hidden @endunless>
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h2 class="sa-card-title">New config</h2>
            <button type="button" class="btn sa-btn-ghost sa-btn-sm" data-reveal="#new-config">Close</button>
        </div>
        <form method="POST" action="{{ route('admin.system-config.store') }}" novalidate>
            @csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="config_key">Key</label>
                    <input id="config_key" name="config_key" class="form-control @error('config_key') is-invalid @enderror" value="{{ old('config_key') }}" placeholder="INVOICE_DEFAULTS">
                    @error('config_key')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="description">Description</label>
                    <input id="description" name="description" class="form-control" value="{{ old('description') }}" placeholder="What this setting controls">
                </div>
                <div class="col-12">
                    <label class="form-label" for="config_value">Value (JSON)</label>
                    <textarea id="config_value" name="config_value" rows="5" spellcheck="false" class="form-control font-monospace @error('config_value') is-invalid @enderror" placeholder='{"footer": "Thank you for your business"}'>{{ old('config_value') }}</textarea>
                    @error('config_value')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Never put passwords, API secrets or webhook URLs here — secrets belong in <code class="sa-code">.env</code>, read through <code class="sa-code">config/services.php</code>.</div>
                </div>
            </div>
            <div class="d-flex gap-2 mt-3">
                <button class="btn sa-btn">Add config</button>
                <button type="button" class="btn sa-btn-ghost" data-reveal="#new-config">Cancel</button>
            </div>
        </form>
    </div>

    <div class="sa-card">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 px-4 pt-4 pb-2">
            <h2 class="sa-card-title">Config keys <span class="sa-muted fw-normal">({{ $configs->count() }})</span></h2>
            <form method="GET" action="{{ route('admin.system-config.index') }}" class="d-flex gap-2">
                <input name="search" class="form-control form-control-sm" style="min-width: 16rem" value="{{ $search }}" placeholder="Search key or description…" aria-label="Search configs">
                <button class="btn sa-btn-ghost sa-btn-sm">Search</button>
                @if ($search !== '')<a href="{{ route('admin.system-config.index') }}" class="btn sa-btn-ghost sa-btn-sm">Reset</a>@endif
            </form>
        </div>
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>Key</th><th>Description</th><th>Value</th><th>Updated</th><th></th></tr></thead>
                <tbody>
                @forelse ($configs as $config)
                    <tr>
                        <td class="text-nowrap"><code class="sa-code">{{ $config->config_key }}</code>@if ($config->is_system)<div class="mt-1"><span class="sa-badge sa-badge-muted">System</span></div>@endif</td>
                        <td class="small sa-muted" style="max-width: 22rem">{{ $config->description }}</td>
                        <td><code class="sa-code d-inline-block text-truncate" style="max-width: 22rem">{{ json_encode($config->config_value, JSON_UNESCAPED_SLASHES) }}</code></td>
                        <td class="small text-nowrap">{{ $config->updated_at?->diffForHumans() }}</td>
                        <td class="text-end"><a href="{{ route('admin.system-config.edit', $config) }}" class="btn sa-btn-ghost sa-btn-sm">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center sa-muted py-4">{{ $search !== '' ? "No config matches \"{$search}\"." : 'No configs yet. Run php artisan db:seed.' }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
