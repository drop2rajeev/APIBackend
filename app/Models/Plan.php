<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\CachedModel;
use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Plans & prices bought per business; the one is_trial row is the free trial; deleted plans are soft-deleted.
 */
class Plan extends Model
{
    use CachedModel, RecordsAuthor, SoftDeletes;

    protected $primaryKey = 'plan_id';

    protected $guarded = ['plan_id'];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'plan_id', 'plan_id');
    }

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'strike_price' => 'decimal:2',
            'features' => 'array',
            'is_trial' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
