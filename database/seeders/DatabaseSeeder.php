<?php

namespace Database\Seeders;

use App\Models\CronMaster;
use Illuminate\Database\Seeder;

/**
 * @author  Rajeev Prakash
 * @purpose Everything a fresh install needs; admins are created with php artisan admin:create, never seeded.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SystemConfigSeeder::class);

        // Upkeep crons every install needs; matched by command, so a re-seed never duplicates or undoes panel edits.
        foreach ([
            ['name' => 'Housekeeping (stuck runs, dead sign-ins, old logs)', 'command' => 'app:housekeeping', 'time' => '03:15'],
            ['name' => 'Clean up old one-time codes', 'command' => 'otp:cleanup', 'time' => '03:20'],
        ] as $cron) {
            CronMaster::withTrashed()->firstOrCreate(['command' => $cron['command']], [
                'name' => $cron['name'], 'frequency' => 'daily', 'schedule_config' => ['time' => $cron['time']],
                'without_overlapping' => true, 'run_in_background' => true, 'is_one_time' => false, 'is_active' => true,
            ]);
        }
    }
}
