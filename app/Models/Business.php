<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\LowercaseAttributes;
use App\Traits\UniqueCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Prakash
 * @purpose A client's shop; has its own subscription, warehouses and employees.
 */
class Business extends Model
{
    use LowercaseAttributes, SoftDeletes, UniqueCode;

    /** @var string */
    protected $primaryKey = 'business_id';

    protected $guarded = ['business_id'];

    /** @var list<string> */
    protected array $lowercase = ['email'];

    protected static function booted(): void
    {
        self::lockCodes(['business_code' => 6]);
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
