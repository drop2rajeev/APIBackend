@extends('admin.layout')

@section('title', 'Dashboard')
@section('eyebrow', 'Welcome back, ' . auth('admin')->user()->name)

@section('content')
    @php
        $stats = [
            ['Clients', $counts['clients'], 1, '<path d="M16 11a4 4 0 1 0-4-4 4 4 0 0 0 4 4zM8 11a3 3 0 1 0-3-3 3 3 0 0 0 3 3zm0 2c-2.7 0-8 1.3-8 4v2h8v-2c0-.8.3-1.5.8-2.1A12 12 0 0 0 8 13zm8 0c-3 0-9 1.5-9 4.5V20h18v-2.5c0-3-6-4.5-9-4.5z"/>'],
            ['Businesses', $counts['businesses'], 2, '<path d="M4 4h16v2H4zm0 4h16l1 6H3zm1 8h14v4H5z"/>'],
            ['Users', $counts['users'], 3, '<path d="M12 12a5 5 0 1 0-5-5 5 5 0 0 0 5 5zm0 2c-3.3 0-10 1.7-10 5v3h20v-3c0-3.3-6.7-5-10-5z"/>'],
            ['Live subscriptions', $counts['active_subscriptions'], 4, '<path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/>'],
            ['Active plans', $counts['plans'], 5, '<path d="M12 2 2 7l10 5 10-5zm-10 10 10 5 10-5-2.4-1.2L12 14.6l-7.6-3.8z"/>'],
            ['Registered apps', $counts['apps'], 6, '<path d="M4 4h7v7H4zm9 0h7v7h-7zM4 13h7v7H4zm9 0h7v7h-7z"/>'],
        ];
    @endphp

    <div class="row g-3 mb-4">
        @foreach ($stats as [$label, $value, $tone, $icon])
            <div class="col-6 col-lg-4 col-xxl-2">
                <div class="sa-card sa-stat" style="--sa-accent: var(--sa-c{{ $tone }}); --sa-accent-soft: var(--sa-c{{ $tone }}-soft)">
                    <div class="sa-stat-icon"><svg viewBox="0 0 24 24" aria-hidden="true">{!! $icon !!}</svg></div>
                    <div class="sa-stat-label">{{ $label }}</div>
                    <div class="sa-stat-value">{{ number_format($value) }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="sa-card p-4 h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h2 class="sa-card-title">Platform</h2>
                    <span class="sa-status">All systems operational</span>
                </div>
                <p class="sa-muted small mb-4">Manage clients, their businesses, plans, registered apps and application settings. Modules light up in the sidebar as they are built.</p>
                <div class="row g-3">
                    @foreach (['Plans & pricing' => 'Tiers × durations, strike prices, limits', 'Apps (OAuth)' => 'Register, rotate and revoke client_id / secret', 'Maintenance' => 'Take the API down / up without a deploy', 'Cache (Redis)' => 'Inspect and clear cache groups'] as $title => $text)
                        <div class="col-sm-6">
                            <div class="sa-tile">
                                <div class="fw-semibold small mb-1">{{ $title }}</div>
                                <div class="small sa-muted">{{ $text }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="sa-card p-4 h-100">
                <h2 class="sa-card-title mb-2">System</h2>
                @foreach ($system as $key => $value)
                    <div class="sa-kv">
                        <span class="sa-muted">{{ $key }}</span>
                        <span class="fw-semibold">{{ $value }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endsection
