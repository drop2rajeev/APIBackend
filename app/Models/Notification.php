<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose One fired notification on one channel; admin rows feed the admin panel bell.
 */
class Notification extends Model
{
    /** @var string */
    protected $primaryKey = 'notification_id';

    protected $guarded = ['notification_id'];

    public function scopeForAdmin(Builder $query, int $adminId): Builder
    {
        return $query->where('admin_id', $adminId)->where('channel', 'push');
    }

    /** Saved lowercase (it can be an email); the DB CHECK constraint rejects any capital letter. */
    protected function recipient(): Attribute
    {
        return Attribute::set(static fn (?string $value): ?string => $value === null ? null : mb_strtolower(trim($value)));
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'delivery_details' => 'array',
            'sent_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }
}
