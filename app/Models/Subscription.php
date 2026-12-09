<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Insert-only subscription period of a business, with the plan as bought in meta.
 */
class Subscription extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'subscription_id';

    protected $guarded = ['subscription_id'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }
}
