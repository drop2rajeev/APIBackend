<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Client;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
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
        $counts = [
            'clients' => Client::query()->count(),
            'businesses' => Business::query()->count(),
            'users' => User::query()->count(),
            'active_subscriptions' => Subscription::query()->live()->count(),
            'plans' => Plan::query()->where('is_active', true)->count(),
            'apps' => Passport::client()->newQuery()->where('revoked', false)->count(),
        ];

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
