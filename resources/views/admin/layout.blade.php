<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Super Admin') · {{ config('app.name') }}</title>
    {{-- Runs before paint: saved theme, else the system preference, so dark mode never flashes white. --}}
    <script>
        (() => {
            let theme = null;
            try { theme = localStorage.getItem('sa-theme'); } catch (e) {}
            document.documentElement.dataset.bsTheme = theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        })();
    </script>
    @vite(['resources/scss/admin.scss', 'resources/js/admin.js'])
    @yield('head')
    @auth('admin')
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @if (\App\Models\SystemConfig::setting('APP_SETTINGS', 'fcm.enabled', false) && \App\Models\SystemConfig::setting('APP_SETTINGS', 'fcm.web.apiKey'))
            {{-- Public Firebase web config from APP_SETTINGS.fcm; admin.js loads the Firebase SDK only when push is switched on. --}}
            <meta name="fcm-config" content="{{ json_encode(\App\Models\SystemConfig::setting('APP_SETTINGS', 'fcm.web')) }}" data-register-url="{{ route('admin.devices.store') }}">
        @endif
    @endauth
</head>
<body class="sa">
@php
    $themeToggle = '<button type="button" class="sa-icon-btn sa-theme-toggle" data-theme-toggle aria-label="Switch light / dark theme">'
        . '<svg class="sa-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>'
        . '<svg class="sa-sun" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10zm0-15h0a1 1 0 0 1 1 1v1a1 1 0 0 1-2 0V3a1 1 0 0 1 1-1zm0 18a1 1 0 0 1 1 1v1a1 1 0 0 1-2 0v-1a1 1 0 0 1 1-1zM4.2 4.2a1 1 0 0 1 1.4 0l.7.7a1 1 0 0 1-1.4 1.4l-.7-.7a1 1 0 0 1 0-1.4zm13.5 13.5a1 1 0 0 1 1.4 0l.7.7a1 1 0 0 1-1.4 1.4l-.7-.7a1 1 0 0 1 0-1.4zM2 12a1 1 0 0 1 1-1h1a1 1 0 0 1 0 2H3a1 1 0 0 1-1-1zm18 0a1 1 0 0 1 1-1h1a1 1 0 0 1 0 2h-1a1 1 0 0 1-1-1zM4.2 19.8a1 1 0 0 1 0-1.4l.7-.7a1 1 0 0 1 1.4 1.4l-.7.7a1 1 0 0 1-1.4 0zM17.7 6.3a1 1 0 0 1 0-1.4l.7-.7a1 1 0 0 1 1.4 1.4l-.7.7a1 1 0 0 1-1.4 0z"/></svg>'
        . '</button>';
@endphp
@if (auth('admin')->check() && ! View::hasSection('bare'))
    @php
        $nav = [
            'Overview' => [
                ['Dashboard', 'admin.dashboard', '<path d="M3 13h8V3H3zm10 8h8V11h-8zM3 21h8v-6H3zm10-18v6h8V3z"/>'],
            ],
            'Customers' => [
                ['Clients', null, '<path d="M16 11a4 4 0 1 0-4-4 4 4 0 0 0 4 4zM8 11a3 3 0 1 0-3-3 3 3 0 0 0 3 3zm0 2c-2.7 0-8 1.3-8 4v2h8v-2c0-.8.3-1.5.8-2.1A12 12 0 0 0 8 13zm8 0c-3 0-9 1.5-9 4.5V20h18v-2.5c0-3-6-4.5-9-4.5z"/>'],
                ['Businesses', null, '<path d="M4 4h16v2H4zm0 4h16l1 6H3zm1 8h14v4H5z"/>'],
                ['Plans', null, '<path d="M12 2 2 7l10 5 10-5zm-10 10 10 5 10-5-2.4-1.2L12 14.6l-7.6-3.8zm0 5 10 5 10-5-2.4-1.2L12 19.6l-7.6-3.8z"/>'],
            ],
            'Platform' => [
                ['Cron jobs', 'admin.crons.index', '<path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2zm0 18a8 8 0 1 1 8-8 8 8 0 0 1-8 8zm.5-13H11v6l5.2 3.2.8-1.3-4.5-2.7z"/>'],
                ['Queue jobs', 'admin.jobs.index', '<path d="M4 6h16v2H4zm0 5h16v2H4zm0 5h10v2H4zm13 0h3v2h-3z"/>'],
                ['Apps (OAuth)', 'admin.apps.index', '<path d="M7 14a5 5 0 1 1 4.9-6H22v4h-2v3h-3v-3h-5.1A5 5 0 0 1 7 14zm0-3a2 2 0 1 0-2-2 2 2 0 0 0 2 2z"/>'],
                ['System Config', 'admin.system-config.index', '<path d="M19.4 13a7.6 7.6 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.5 7.5 0 0 0-1.7-1L15 3h-4l-.4 2.6a7.5 7.5 0 0 0-1.7 1l-2.5-1-2 3.5L6.6 11a7.6 7.6 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1a7.5 7.5 0 0 0 1.7 1L11 21h4l.4-2.6a7.5 7.5 0 0 0 1.7-1l2.5 1 2-3.5zM13 15.5A3.5 3.5 0 1 1 16.5 12 3.5 3.5 0 0 1 13 15.5z"/>'],
                ['Cache (Redis)', null, '<path d="M12 3C7 3 3 4.8 3 7v10c0 2.2 4 4 9 4s9-1.8 9-4V7c0-2.2-4-4-9-4zm0 2c4.4 0 7 1.5 7 2s-2.6 2-7 2-7-1.5-7-2 2.6-2 7-2z"/>'],
                ['Audit log', 'admin.audit-log', '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm-1 7V3.5L18.5 9zM8 13h8v2H8zm0 4h8v2H8zm0-8h3v2H8z"/>'],
                ['Maintenance', 'admin.maintenance.index', '<path d="M22 19 13 10a6 6 0 0 0-7.9-7.4l3.5 3.5-2.5 2.5-3.5-3.5A6 6 0 0 0 10 13l9 9z"/>'],
            ],
        ];
        $bellQuery = \App\Models\Notification::query()->forAdmin(auth('admin')->id());
        $bellUnread = (clone $bellQuery)->whereNull('read_at')->count();
        $bellItems = $bellQuery->latest('notification_id')->limit(8)->get(['title', 'body', 'read_at', 'created_at']);
    @endphp
    <div class="sa-shell">
        <aside class="sa-sidebar">
            <div class="d-flex align-items-center gap-2 px-2 mb-2">
                <span class="sa-logo">AB</span>
                <div class="lh-sm">
                    <div class="fw-semibold">{{ config('app.name') }}</div>
                    <div class="small sa-muted">Super Admin</div>
                </div>
            </div>
            <nav class="sa-nav">
                @foreach ($nav as $section => $links)
                    <div class="sa-nav-label">{{ $section }}</div>
                    @foreach ($links as [$label, $route, $icon])
                        <a href="{{ $route ? route($route) : '#' }}"
                           class="sa-nav-link {{ $route && request()->routeIs(str_replace('.index', '.*', $route)) ? 'active' : '' }} {{ $route ? '' : 'disabled' }}">
                            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">{!! $icon !!}</svg>
                            {{ $label }}
                            @unless ($route)<span class="sa-soon">Soon</span>@endunless
                        </a>
                    @endforeach
                @endforeach
            </nav>
            <div class="sa-sidebar-footer">v1 · {{ app()->environment() }}</div>
        </aside>

        <main class="sa-main">
            <header class="sa-topbar">
                <div>
                    <div class="small sa-muted">@yield('eyebrow', 'Control centre')</div>
                    <h1 class="h5 mb-0 fw-semibold">@yield('title', 'Super Admin')</h1>
                </div>
                <div class="d-flex align-items-center gap-2">
                    {!! $themeToggle !!}
                    <div class="dropdown">
                        <button class="sa-icon-btn sa-bell" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications{{ $bellUnread ? ", {$bellUnread} unread" : '' }}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22a2.5 2.5 0 0 0 2.4-2h-4.8a2.5 2.5 0 0 0 2.4 2zm7-6V11a7 7 0 0 0-5.5-6.8V3.5a1.5 1.5 0 0 0-3 0v.7A7 7 0 0 0 5 11v5l-2 2v1h18v-1z"/></svg>
                            @if ($bellUnread)<span class="sa-bell-badge">{{ $bellUnread > 99 ? '99+' : $bellUnread }}</span>@endif
                        </button>
                        <div class="dropdown-menu dropdown-menu-end sa-bell-menu">
                            <div class="sa-bell-head">
                                <span class="fw-semibold">Notifications</span>
                                @if ($bellUnread)
                                    <form method="POST" action="{{ route('admin.notifications.read') }}">
                                        @csrf
                                        <button type="submit" class="btn btn-link sa-link small p-0">Mark all as read</button>
                                    </form>
                                @endif
                            </div>
                            @forelse ($bellItems as $item)
                                <div class="sa-bell-item {{ $item->read_at ? '' : 'unread' }}">
                                    <div class="fw-semibold small">{{ $item->title }}</div>
                                    <div class="small sa-muted">{{ $item->body }}</div>
                                    <div class="sa-bell-time">{{ $item->created_at?->diffForHumans() }}</div>
                                </div>
                            @empty
                                <div class="px-3 py-4 text-center small sa-muted">You're all caught up.</div>
                            @endforelse
                            <div class="px-3 py-2 border-top d-none" data-push-enable style="border-color: var(--sa-border) !important">
                                <button type="button" class="btn btn-sm sa-btn-ghost w-100">Enable push on this device</button>
                            </div>
                        </div>
                    </div>
                    <div class="dropdown">
                        <button class="btn p-0 border-0 d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <span class="sa-avatar">{{ strtoupper(substr(auth('admin')->user()->name, 0, 1)) }}</span>
                            <span class="text-start d-none d-md-block lh-sm">
                                <span class="d-block small fw-semibold" style="color: var(--sa-text)">{{ auth('admin')->user()->name }}</span>
                                <span class="d-block small sa-muted">{{ auth('admin')->user()->email }}</span>
                            </span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end sa-bell-menu" style="width: 14rem">
                            <form method="POST" action="{{ route('admin.logout') }}" class="p-2">
                                @csrf
                                <button type="submit" class="btn btn-sm sa-btn-ghost w-100">Log out</button>
                            </form>
                        </div>
                    </div>
                </div>
            </header>
            <div class="sa-page">
                @if (session('status'))
                    <div class="alert sa-alert mb-4">{{ session('status') }}</div>
                @endif
                @if (session('error'))
                    <div class="alert alert-danger mb-4" role="alert">{{ session('error') }}</div>
                @endif
                @yield('content')
            </div>
        </main>
    </div>
@else
    {{-- Guest pages, and pages marked @section('bare') such as the verify-email notice. --}}
    <div class="sa-auth-theme">{!! $themeToggle !!}</div>
    <div class="sa-auth">
        <div class="sa-auth-card sa-card">
            <div class="text-center mb-4">
                <span class="sa-logo mb-3">AB</span>
                <h1 class="h4 fw-semibold mb-1">@yield('title', 'Super Admin')</h1>
                <div class="sa-muted small">@yield('subtitle', 'Control centre') · {{ config('app.name') }}</div>
            </div>
            @if (session('status'))
                <div class="alert sa-alert small">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="alert alert-danger small" role="alert">{{ session('error') }}</div>
            @endif
            @yield('content')
        </div>
    </div>
@endif
</body>
</html>
