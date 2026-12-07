<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CronLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Query budget of each admin page (layout + bell included): an extra DB call fails the build. */
final class AdminPageQueriesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pages_stay_within_their_query_budget(): void
    {
        $admin = Admin::query()->create(['name' => 'Budget test', 'email' => 'budget-' . Str::lower(Str::random(8)) . '@example.test', 'password' => 'Budget-password-123!', 'is_active' => true]);
        $admin->forceFill(['email_verified_at' => now()])->save();
        // A run with an admin, so the logs page's eager loads are counted too.
        CronLog::query()->forceCreate(['command' => 'about', 'trigger_type' => 'manual', 'status' => 'success', 'created_by' => $admin->admin_id]);
        // Second request (cache warm): bell 1 + the page's own reads.
        $budget = ['admin.dashboard' => 1, 'admin.audit-log' => 4, 'admin.jobs.failed' => 4, 'admin.crons.index' => 5, 'admin.crons.logs' => 5];

        foreach ($budget as $route => $maxQueries) {
            $this->actingAs($admin, 'admin')->get(route($route))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin, 'admin')->get(route($route))->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            $this->assertLessThanOrEqual($maxQueries, count($queries), $route . ":\n" . implode("\n", $queries));
        }
    }
}
