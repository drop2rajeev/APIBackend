<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose A payment link on the client's own gateway for an order or on account; paid only by the signed gateway webhook.
 */
class PaymentLink extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'payment_link_id';

    protected $guarded = ['payment_link_id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expires_at' => 'datetime',
        ];
    }
}
