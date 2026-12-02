<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CronService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Prakash
 * @purpose A registered cron (V3 sys_cron_master): Artisan command + schedule + cached run totals.
 */
class Cron extends Model
{
    use SoftDeletes;

    /** @var string */
    protected $primaryKey = 'cron_id';

    protected $guarded = ['cron_id'];

    protected static function booted(): void
    {
        // Any change to the registry must reach the next scheduler tick, so the cached schedule is dropped here, not in every caller.
        static::saved(static fn () => app(CronService::class)->flushSchedule());
        static::deleted(static fn () => app(CronService::class)->flushSchedule());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    protected function casts(): array
    {
        return [
            'schedule_config' => 'array',
            'without_overlapping' => 'boolean',
            'run_in_background' => 'boolean',
            'is_one_time' => 'boolean',
            'is_active' => 'boolean',
            'last_run_at' => 'datetime',
        ];
    }
}
