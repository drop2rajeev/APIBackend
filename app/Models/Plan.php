<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\CachedModel;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose A subscription plan row: tier + duration + price, bought per business.
 */
class Plan extends Model
{
    use CachedModel;

    /** @var string */
    protected $primaryKey = 'plan_id';

    protected $guarded = ['plan_id'];

    protected function casts(): array
    {
        return ['features' => 'array', 'is_active' => 'boolean'];
    }
}
