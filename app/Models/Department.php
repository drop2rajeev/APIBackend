<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Access set of a client (areas × level + money); the four defaults are seeded with the client's first business.
 */
class Department extends Model
{
    use RecordsAuthor, SoftDeletes;

    /** Areas a department opens => label; the API checks can(area, level) against these keys. */
    public const AREAS = [
        'sales' => 'Sales & held bills',
        'orders' => 'Orders & returns',
        'customers' => 'Customers',
        'products' => 'Products & labels',
        'stock' => 'Stock',
        'purchases' => 'Purchases',
        'vendors' => 'Vendors',
        'payments' => 'Payments & links',
        'expenses' => 'Expenses',
        'reports' => 'Reports',
        'staff' => 'Staff',
        'settings' => 'Business settings',
    ];

    /** Levels in rising order: each one includes the ones before it. */
    public const LEVELS = ['none', 'view', 'edit', 'approve'];

    /** The four seeded departments: name => [levels in AREAS order, can see money]. */
    public const DEFAULTS = [
        'Management' => [['approve', 'approve', 'edit', 'edit', 'approve', 'edit', 'view', 'edit', 'view', 'view', 'none', 'none'], false],
        'Accounts' => [['none', 'view', 'view', 'view', 'view', 'approve', 'edit', 'approve', 'approve', 'view', 'none', 'none'], true],
        'Sales counter' => [['edit', 'edit', 'edit', 'view', 'view', 'none', 'none', 'edit', 'none', 'none', 'none', 'none'], false],
        'Warehouse' => [['none', 'view', 'none', 'edit', 'approve', 'edit', 'view', 'none', 'none', 'none', 'none', 'none'], false],
    ];

    protected $primaryKey = 'department_id';

    protected $guarded = ['department_id'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'is_system' => 'boolean',
        ];
    }

    /**
     * Department access with one person's changes on top; missing areas are none.
     *
     * @return array{areas: array<string, string>, money: bool}
     */
    public static function effectivePermissions(?array $department, ?array $personal): array
    {
        $areas = array_fill_keys(array_keys(self::AREAS), 'none');

        return [
            // Personal levels win over the department's; unknown area keys are dropped.
            'areas' => array_intersect_key(
                array_replace($areas, $department['areas'] ?? [], $personal['areas'] ?? []),
                $areas,
            ),
            'money' => (bool) ($personal['money'] ?? $department['money'] ?? false),
        ];
    }

    /** The four default departments of a new client, in one INSERT. */
    public static function createDefaultsFor(int $clientId, int $authorId): void
    {
        $now = now();
        $rows = [];
        foreach (self::DEFAULTS as $name => [$levels, $canSeeMoney]) {
            $permissions = [
                'areas' => array_combine(array_keys(self::AREAS), $levels),
                'money' => $canSeeMoney,
            ];

            $rows[] = [
                'client_id' => $clientId,
                'name' => $name,
                'permissions' => json_encode($permissions),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
                'created_by' => $authorId,
                'updated_by' => $authorId,
            ];
        }
        self::query()->insert($rows);
    }
}
