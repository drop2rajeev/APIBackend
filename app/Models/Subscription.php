<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose One subscription period of a business (trial, purchase, renewal).
 */
class Subscription extends Model
{
    /** @var string */
    protected $primaryKey = 'subscription_id';

    protected $guarded = ['subscription_id'];

    /** Trial or paid period that has not ended yet. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('subscription_status', ['trial', 'active'])->where('ends_at', '>', now());
    }

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
