@extends('admin.layout')

@section('title', 'Apps (OAuth)')
@section('eyebrow', 'Platform')

@section('content')
    @php $formHasErrors = $errors->hasAny(['name', 'grant', 'confidential']); @endphp

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <p class="small sa-muted mb-0">Only apps registered here can call the API. Revoking an app signs out every one of its users at once.</p>
        <button type="button" class="btn sa-btn" data-reveal="#new-app" aria-expanded="{{ $formHasErrors ? 'true' : 'false' }}">+ Register app</button>
    </div>

    <div id="new-app" class="sa-card p-4 mb-4" @unless ($formHasErrors) hidden @endunless>
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h2 class="sa-card-title">Register an app</h2>
            <button type="button" class="btn sa-btn-ghost sa-btn-sm" data-reveal="#new-app">Close</button>
        </div>
        <form method="POST" action="{{ route('admin.apps.store') }}" novalidate>
            @csrf
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="form-label" for="name">Name</label>
                    <input id="name" name="name" maxlength="100" class="form-control @error('name') is-invalid @enderror" value="{{ old('name') }}" placeholder="Vue web app">
                    @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="grant">Grant type</label>
                    <select id="grant" name="grant" class="form-select @error('grant') is-invalid @enderror">
                        @foreach ($grants as $value => $label)
                            <option value="{{ $value }}" @selected(old('grant', 'password') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('grant')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input type="hidden" name="confidential" value="0">
                        <input class="form-check-input" type="checkbox" id="confidential" name="confidential" value="1" @checked(old('confidential'))>
                        <label class="form-check-label" for="confidential">Confidential (has a secret)</label>
                    </div>
                </div>
            </div>
            <div class="form-text">Browser and mobile apps cannot keep a secret: leave them public. Server-to-server apps are always confidential.</div>
            <div class="d-flex gap-2 mt-3">
                <button class="btn sa-btn">Register</button>
                <button type="button" class="btn sa-btn-ghost" data-reveal="#new-app">Cancel</button>
            </div>
        </form>
    </div>

    <div class="sa-card">
        <div class="px-4 pt-4 pb-2"><h2 class="sa-card-title">Registered apps <span class="sa-muted fw-normal">({{ $apps->count() }})</span></h2></div>
        <div class="sa-table-wrap">
            <table class="sa-table">
                <thead><tr><th>App</th><th>Grant</th><th>Client ID</th><th>Live sessions</th><th>Users</th><th>Devices</th><th>Created</th><th></th></tr></thead>
                <tbody>
                @forelse ($apps as $app)
                    @php $use = $usage->get($app->id); @endphp
                    <tr style="{{ $app->revoked ? 'opacity:.55' : '' }}">
                        <td>
                            <div class="fw-semibold">{{ $app->name }} @if ($app->revoked)<span class="sa-badge sa-badge-failed ms-1">Revoked</span>@endif</div>
                            <div class="small sa-muted">{{ $app->confidential() ? 'Confidential' : 'Public' }}</div>
                        </td>
                        <td class="small">{{ $app->hasGrantType('client_credentials') ? 'Client credentials' : 'Password' }}</td>
                        <td><code class="sa-code">{{ $app->id }}</code></td>
                        <td>{{ $use['sessions'] ?? 0 }}</td>
                        <td>{{ $use['users'] ?? 0 }}</td>
                        <td>{{ $use['devices'] ?? 0 }}</td>
                        <td class="small text-nowrap">{{ $app->created_at?->format('d M Y') }}</td>
                        <td class="text-end"><a href="{{ route('admin.apps.show', $app->id) }}" class="btn sa-btn-ghost sa-btn-sm">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center sa-muted py-4">No apps yet: nothing can call the API until you register one.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
