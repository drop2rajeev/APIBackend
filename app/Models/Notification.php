<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Delivery record of every email / SMS / push (queued → sent / failed); push rows are also the bell feed.
 */
class Notification extends Model
{
    protected $primaryKey = 'notification_id';

    protected $guarded = ['notification_id'];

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
