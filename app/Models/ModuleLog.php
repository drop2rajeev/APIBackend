<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\AuditTrail;
use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Gupta
 *
 * @purpose One insert-only z_<module>_logs table per client module (same columns), read by that module's History tab; one class serves them all.
 */
class ModuleLog extends Model
{
    use AuditTrail, RecordsAuthor;

    /** Each module's table, its primary key and its actions with their labels; a new module adds its entry and its table. */
    public const MODULES = [
        'company' => [
            'table' => 'z_client_logs',
            'key' => 'client_log_id',
            'actions' => [
                'updated' => 'Company settings changed',
                'integration_saved' => 'Integration saved',
            ],
        ],
        'business' => [
            'table' => 'z_business_logs',
            'key' => 'business_log_id',
            'actions' => [
                'created' => 'Business added',
                'updated' => 'Profile changed',
                'address_updated' => 'Address changed',
                'logo_updated' => 'Logo changed',
                'trial_started' => 'Free trial started',
            ],
        ],
        'departments' => [
            'table' => 'z_department_logs',
            'key' => 'department_log_id',
            'actions' => [
                'created' => 'Department added',
                'updated' => 'Department changed',
                'deleted' => 'Department deleted',
                'restored' => 'Department restored',
            ],
        ],
        'staff' => [
            'table' => 'z_employee_logs',
            'key' => 'employee_log_id',
            'actions' => [
                'invited' => 'Invited',
                'invite_resent' => 'Invite sent again',
                'updated' => 'Access changed',
                'disabled' => 'Disabled',
                'enabled' => 'Enabled',
                'removed' => 'Removed',
                'restored' => 'Restored',
            ],
        ],
        'products' => [
            'table' => 'z_product_logs',
            'key' => 'product_log_id',
            'actions' => [
                'created' => 'Product added',
                'updated' => 'Product changed',
                'barcode_generated' => 'Barcode generated',
                'deleted' => 'Product deleted',
            ],
        ],
        'parties' => [
            'table' => 'z_party_logs',
            'key' => 'party_log_id',
            'actions' => [
                'created' => 'Added',
                'updated' => 'Details changed',
                'address_added' => 'Address added',
                'address_updated' => 'Address changed',
                'address_deleted' => 'Address deleted',
                'credit_note_issued' => 'Credit note given',
                'deleted' => 'Deleted',
            ],
        ],
        'purchases' => [
            'table' => 'z_purchase_logs',
            'key' => 'purchase_log_id',
            'actions' => [
                'created' => 'Draft saved',
                'updated' => 'Draft changed',
                'received' => 'Received into stock',
                'cancelled' => 'Cancelled',
            ],
        ],
        'expenses' => [
            'table' => 'z_expense_logs',
            'key' => 'expense_log_id',
            'actions' => [
                'created' => 'Added',
                'updated' => 'Changed',
                'deleted' => 'Deleted',
            ],
        ],
        'orders' => [
            'table' => 'z_order_logs',
            'key' => 'order_log_id',
            'actions' => [
                'held' => 'Bill held',
                'updated' => 'Bill changed',
                'confirmed' => 'Confirmed',
                'cancelled' => 'Cancelled',
                'return_requested' => 'Return requested',
                'return_approved' => 'Return approved',
                'return_rejected' => 'Return rejected',
                'return_received' => 'Returned goods received',
                'refunded' => 'Return refunded',
                'commission_set' => 'Commission set',
                'commission_changed' => 'Commission changed',
                'commission_removed' => 'Commission removed',
                'commission_paid' => 'Commission paid',
                'link_created' => 'Payment link sent',
                'link_paid' => 'Paid by payment link',
                'link_cancelled' => 'Payment link cancelled',
            ],
        ],
    ];

    /** Billing is the owner's: partners never see these rows. */
    public const OWNER_ONLY_ACTIONS = ['trial_started'];

    /** Columns that change on every save and say nothing about the change. */
    private const IGNORED_CHANGES = ['created_at', 'updated_at', 'created_by', 'updated_by'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changed_values' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'user_id');
    }

    /** A query on one module's table; rows it returns keep that table. */
    public static function in(string $module): Builder
    {
        $log = new self;
        $log->setTable(self::MODULES[$module]['table']);
        $log->setKeyName(self::MODULES[$module]['key']);

        return $log->newQuery();
    }

    /** One INSERT; created_by is the signed-in person (RecordsAuthor). */
    public static function record(string $module, string $action, array $keys, array $values = []): void
    {
        self::in($module)->create([
            ...$keys,
            'action' => $action,
            'changed_values' => $values === [] ? null : self::withoutSecrets($values),
            'ip_address' => request()->ip(),
        ]);
    }

    /** Old → new of every column the last save changed; [] when nothing changed. */
    public static function changesOf(Model $model): array
    {
        $previous = $model->getPrevious();
        $changes = [];

        foreach ($model->getChanges() as $column => $newValue) {
            if (in_array($column, self::IGNORED_CHANGES, true)) {
                continue;
            }

            $oldValue = $previous[$column] ?? null;

            // Raw attributes hold JSON text; the log keeps the decoded list.
            if ($model->hasCast($column, ['array', 'json'])) {
                $oldValue = is_string($oldValue) ? json_decode($oldValue, true) : $oldValue;
                $newValue = is_string($newValue) ? json_decode($newValue, true) : $newValue;
            }

            $changes[$column] = ['old' => $oldValue, 'new' => $newValue];
        }

        return $changes;
    }

    /** Every module table, each in batches. */
    public static function clearExpired(): int
    {
        $deleted = 0;

        foreach (array_keys(self::MODULES) as $module) {
            $deleted += self::deleteExpired(self::in($module));
        }

        return $deleted;
    }
}
