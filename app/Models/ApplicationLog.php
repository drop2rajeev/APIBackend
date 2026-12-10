<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\AuditTrail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Insert-only audit trail of super-admin writes and sign-in attempts, shown at Admin → Audit log.
 */
class ApplicationLog extends Model
{
    use AuditTrail;

    /** Every admin area that writes here, with its actions; a new admin module adds its entry (labels feed the panel's filters). */
    public const ADMIN_MODULES = [
        'sign_in' => [
            'label' => 'Sign-in',
            'actions' => [
                'signed_in' => 'Signed in',
                'failed' => 'Failed',
                'signed_out' => 'Signed out',
                'signed_out_everywhere' => 'Signed out everywhere',
                'reset_link_requested' => 'Reset link requested',
                'password_reset' => 'Password reset',
                'email_verified' => 'Email verified',
            ],
        ],
        'plans' => [
            'label' => 'Plans & prices',
            'actions' => [
                'created' => 'Created',
                'updated' => 'Updated',
                'enabled' => 'Enabled',
                'disabled' => 'Disabled',
                'deleted' => 'Deleted',
            ],
        ],
    ];

    protected $table = 'z_application_logs';

    protected $primaryKey = 'application_log_id';

    protected $guarded = ['application_log_id'];

    protected function casts(): array
    {
        return ['changed_values' => 'array'];
    }

    /** @return BelongsTo<Admin, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id', 'admin_id');
    }

    /** One INSERT by the admin the auth middleware already resolved; never a token lookup of its own. */
    public static function record(string $module, string $action, ?int $recordId = null, array $values = []): void
    {
        $guard = auth('sanctum');
        $signedIn = $guard->hasUser() ? $guard->user() : null;

        self::write($module, $action, $recordId, $values, $signedIn instanceof Admin ? $signedIn : null);
    }

    /** A sign-in event names its own admin (or none): a stale bearer token on a sign-in route must not claim it. */
    public static function recordSignIn(string $action, ?Admin $admin, array $values = []): void
    {
        self::write('sign_in', $action, $admin?->admin_id, $values, $admin);
    }

    private static function write(string $module, string $action, ?int $recordId, array $values, ?Admin $admin): void
    {
        static::query()->create([
            'admin_id' => $admin?->admin_id,
            'module_name' => $module,
            'action' => $action,
            'record_id' => $recordId,
            'changed_values' => $values === [] ? null : self::withoutSecrets($values),
            'ip_address' => request()->ip(),
            'created_by' => $admin?->admin_id ?? Admin::AUTOMATED_SYSTEM_ID,
        ]);
    }
}
