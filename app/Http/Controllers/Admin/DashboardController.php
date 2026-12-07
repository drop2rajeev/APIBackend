<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Client;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Laravel\Passport\Passport;

/**
 * @author  Rajeev Prakash
 * @purpose Super admin dashboard: platform counts and runtime status.
 */
final class DashboardController extends Controller
{
    public function __invoke(): View
    {
        // One round trip (each count a sub-select through its model, so soft deletes and scopes still apply), cached a minute; plans come from their cached model.
        $counts = Cache::remember('admin:dashboard:counts', 60, static fn (): array => [
            ...(array) DB::query()
                ->selectSub(Client::query()->selectRaw('count(*)'), 'clients')
                ->selectSub(Business::query()->selectRaw('count(*)'), 'businesses')
                ->selectSub(User::query()->selectRaw('count(*)'), 'users')
                ->selectSub(Subscription::query()->live()->selectRaw('count(*)'), 'active_subscriptions')
                ->selectSub(Passport::client()->newQuery()->where('revoked', false)->selectRaw('count(*)'), 'apps')
                ->first(),
            'plans' => Plan::cached()->where('is_active', true)->count(),
        ]);

        $system = [
            'Environment' => app()->environment(),
            'Laravel' => app()->version(),
            'PHP' => PHP_VERSION,
            'Database' => DB::connection()->getDriverName(),
            'Cache' => config('cache.default'),
            'Queue' => config('queue.default'),
            'Timezone' => config('app.timezone'),
        ];

        return view('admin.dashboard', ['counts' => $counts, 'system' => $system]);
    }
}
