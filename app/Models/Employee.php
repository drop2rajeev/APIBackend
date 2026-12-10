<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose A partner or employee of one business, with their department and personal access changes.
 */
class Employee extends Model
{
    use RecordsAuthor, SoftDeletes;

    public const ROLES = ['partner', 'employee'];

    public const STATUSES = ['invited', 'active', 'disabled'];

    protected $primaryKey = 'employee_id';

    protected $guarded = ['employee_id'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'invite_expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id', 'department_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'business_id');
    }
}
