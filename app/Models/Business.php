<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Prakash
 * @purpose A client's shop; has its own subscription, warehouses and employees.
 */
class Business extends Model
{
    use SoftDeletes;

    /** @var string */
    protected $primaryKey = 'business_id';

    protected $guarded = ['business_id'];

    /** Saved lowercase and trimmed; the DB CHECK constraint rejects any capital letter. */
    protected function email(): Attribute
    {
        return Attribute::set(static fn (?string $value): ?string => $value === null ? null : mb_strtolower(trim($value)));
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'started_on' => 'date',
            'subscription_ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
