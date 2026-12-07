<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Audit trail (z_application_log): who changed what, when and from where; admin actions write here through record().
 */
class ApplicationLog extends Model
{
    /** @var string */
    protected $table = 'z_application_log';

    /** @var string */
    protected $primaryKey = 'application_log_id';

    protected $guarded = ['application_log_id'];

    /** Areas the admin panel writes; a fixed list, so filters never need a DISTINCT over the whole trail. */
    public const array ADMIN_MODULES = [
        'admin_auth' => 'Sign-in', 'system_config' => 'System config', 'maintenance' => 'Maintenance', 'oauth_app' => 'Apps (OAuth)',
        'cron' => 'Crons', 'cron_run' => 'Cron runs', 'queue_job' => 'Queue jobs', 'admin_device' => 'Push devices',
    ];

    /** Fields never written to the trail, even when they change. */
    private const array HIDDEN_FIELDS = ['password', 'secret', 'remember_token', 'updated_at', 'created_at', 'updated_by', 'created_by'];

    /** Log one admin action; an audit failure is reported but never undoes the action it describes. */
    public static function record(string $module, string $action, ?int $recordId = null, ?array $values = null, ?int $adminId = null): void
    {
        try {
            self::query()->create([
                'admin_id' => $adminId ?? auth('admin')->id(),
                'module_name' => $module,
                'record_id' => $recordId,
                'action' => $action,
                'changed_values' => $values,
                'ip_address' => request()?->ip(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Only what changed, one entry per field path: ['web.appId' => ['old' => '', 'new' => 'A']]; nested arrays are compared leaf by leaf. */
    public static function changes(array $old, array $new): array
    {
        [$old, $new] = [Arr::dot($old), Arr::dot($new)];
        $changes = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $path) {
            if (($old[$path] ?? null) !== ($new[$path] ?? null)) {
                $changes[$path] = ['old' => $old[$path] ?? null, 'new' => $new[$path] ?? null];
            }
        }

        return $changes;
    }

    /** changes() of the fields the model's last save changed (JSON columns compared inside); null when nothing that matters changed. */
    public static function diff(Model $model): ?array
    {
        $new = array_diff_key($model->getChanges(), array_flip(self::HIDDEN_FIELDS));
        // Raw JSON columns (e.g. schedule_config) are decoded, so a change shows as schedule_config.time, not two JSON strings.
        $decode = static fn ($value) => is_string($value) && str_starts_with(ltrim($value), '{') && json_validate($value) ? json_decode($value, true) : $value;

        return self::changes(array_map($decode, array_intersect_key($model->getPrevious(), $new)), array_map($decode, $new)) ?: null;
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id', 'admin_id');
    }

    protected function casts(): array
    {
        return ['changed_values' => 'array'];
    }
}
