@extends('admin.layout')

@section('title', 'Maintenance')
@section('eyebrow', 'Platform')

@section('content')
    @php
        $m = $maintenance;
        $endsAt = filled($m['ends_at'] ?? null) ? \Illuminate\Support\Carbon::parse($m['ends_at']) : null;
        $isDown = ($m['enabled'] ?? false) && ! $endsAt?->isPast();
        $allowed = array_map('strval', (array) old('allow_app_ids', $m['allow_app_ids'] ?? []));
    @endphp

    <div class="sa-card sa-stat mb-4" style="--sa-accent: var(--sa-c{{ $isDown ? 3 : 4 }}); --sa-accent-soft: var(--sa-c{{ $isDown ? 3 : 4 }}-soft)">
        <div class="sa-stat-label">API status</div>
        <div class="sa-stat-value">{{ $isDown ? 'Down for maintenance' : 'Up' }}</div>
        <div class="small sa-muted mt-1">
            @if ($isDown)
                Every app not allowed below gets 503{{ $endsAt ? ' until ' . $endsAt->format('d M Y, H:i') : '' }}. This admin panel is never blocked.
            @else
                All registered apps can call the API.
            @endif
        </div>
    </div>

    <div class="sa-card p-4">
        <form method="POST" action="{{ route('admin.maintenance.update') }}" novalidate>
            @csrf @method('PUT')
            <div class="form-check form-switch mb-3">
                <input type="hidden" name="enabled" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" value="1" @checked(old('enabled', $m['enabled'] ?? false))>
                <label class="form-check-label fw-semibold" for="enabled">Maintenance mode (API down)</label>
            </div>
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label" for="message">Message shown to apps</label>
                    <input id="message" name="message" maxlength="255" class="form-control @error('message') is-invalid @enderror" value="{{ old('message', $m['message'] ?? 'We are down for maintenance. Please try again shortly.') }}">
                    @error('message')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="ends_at">Ends at (optional)</label>
                    <input id="ends_at" name="ends_at" type="datetime-local" class="form-control @error('ends_at') is-invalid @enderror" value="{{ old('ends_at', $endsAt?->timezone(config('app.timezone'))->format('Y-m-d\TH:i')) }}">
                    @error('ends_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">The API comes back by itself at this time ({{ config('app.timezone') }}).</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="retry_after">Retry after (seconds, optional)</label>
                    <input id="retry_after" name="retry_after" type="number" min="0" max="86400" class="form-control @error('retry_after') is-invalid @enderror" value="{{ old('retry_after', ($m['retry_after'] ?? 0) ?: '') }}">
                    @error('retry_after')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Sent as the Retry-After header; empty = time left until "Ends at".</div>
                </div>
                <div class="col-12">
                    <label class="form-label">Apps that keep working</label>
                    @forelse ($apps as $app)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="app-{{ $app->id }}" name="allow_app_ids[]" value="{{ $app->id }}" @checked(in_array((string) $app->id, $allowed, true))>
                            <label class="form-check-label" for="app-{{ $app->id }}">{{ $app->name }} <code class="sa-code small">{{ $app->id }}</code></label>
                        </div>
                    @empty
                        <div class="small sa-muted">No active apps registered.</div>
                    @endforelse
                    @error('allow_app_ids.*')<div class="small" style="color: var(--sa-danger)">{{ $message }}</div>@enderror
                </div>
            </div>
            <button class="btn sa-btn mt-4">Save</button>
        </form>
    </div>
@endsection
