<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApplicationLog;
use App\Models\CronMaster;
use Tests\TestCase;

/** The audit trail keeps only what changed, per field path. */
final class AuditChangesTest extends TestCase
{
    public function test_only_the_changed_nested_field_is_kept(): void
    {
        $old = ['web' => ['appId' => '', 'apiKey' => ''], 'enabled' => false];
        $new = ['web' => ['appId' => 'A', 'apiKey' => ''], 'enabled' => false];

        $this->assertSame(['web.appId' => ['old' => '', 'new' => 'A']], ApplicationLog::changes($old, $new));
    }

    public function test_added_and_removed_keys_show_null_on_the_missing_side(): void
    {
        $this->assertSame(
            ['a' => ['old' => 1, 'new' => null], 'b' => ['old' => null, 'new' => 2]],
            ApplicationLog::changes(['a' => 1], ['b' => 2]),
        );
    }

    public function test_model_diff_looks_inside_json_columns(): void
    {
        $cron = new CronMaster();
        $cron->setRawAttributes(['name' => 'Nightly', 'schedule_config' => '{"time":"02:00"}', 'updated_at' => '2026-12-01 00:00:00'], true);
        $cron->setRawAttributes(['name' => 'Nightly', 'schedule_config' => '{"time":"03:00"}', 'updated_at' => '2026-12-07 00:00:00']);
        $cron->syncChanges();

        $this->assertSame(['schedule_config.time' => ['old' => '02:00', 'new' => '03:00']], ApplicationLog::diff($cron));
    }
}
