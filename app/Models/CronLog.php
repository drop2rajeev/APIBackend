<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Prakash
 * @purpose One command run, scheduled or manual, with its output (V3 sys_cron_logs).
 */
class CronLog extends Model
{
    /** @var string */
    protected $primaryKey = 'cron_log_id';

    protected $guarded = ['cron_log_id'];

    public function cron(): BelongsTo
    {
        return $this->belongsTo(CronMaster::class, 'cron_master_id', 'cron_master_id')->withTrashed();
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by', 'admin_id');
    }

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
