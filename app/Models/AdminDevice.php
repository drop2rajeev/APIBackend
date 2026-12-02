<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose A browser / phone an admin enabled push on (FCM token).
 */
class AdminDevice extends Model
{
    /** @var string */
    protected $primaryKey = 'admin_device_id';

    protected $guarded = ['admin_device_id'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }
}
