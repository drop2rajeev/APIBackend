<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\LowercaseAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose One fired notification on one channel; admin rows feed the admin panel bell.
 */
class Notification extends Model
{
    use LowercaseAttributes;

    /** @var string */
    protected $primaryKey = 'notification_id';

    protected $guarded = ['notification_id'];

    public function scopeForAdmin(Builder $query, int $adminId): Builder
    {
        return $query->where('admin_id', $adminId)->where('channel', 'push');
    }

    /** @var list<string> */
    protected array $lowercase = ['recipient'];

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
