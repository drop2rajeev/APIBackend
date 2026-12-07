@extends('admin.layout')

@section('title', 'System Config')
@section('eyebrow', 'Platform')

@section('content')
    <p class="small sa-muted mb-3">Application settings stored in the database, cached for 24 h; every save applies on the next request. The rows are defined by the system: edit values here, a new setting joins one of these as a section.</p>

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
                        <td class="text-nowrap"><code class="sa-code">{{ $config->config_key }}</code></td>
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
