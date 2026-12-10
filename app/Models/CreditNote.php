<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Store credit of one customer, from a return or given by hand; spent as a payment on later orders, in parts.
 */
class CreditNote extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'credit_note_id';

    protected $guarded = ['credit_note_id'];

    protected function casts(): array
    {
        return [
            'credit_note_date' => 'date:Y-m-d',
            'expires_on' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'used_amount' => 'decimal:2',
        ];
    }

    /** What is left to spend today: nothing once used up, cancelled or past its last day. */
    public function balance(): float
    {
        $isExpired = $this->expires_on !== null && $this->expires_on->lt(today());
        if ($this->status !== 'open' || $isExpired) {
            return 0.0;
        }

        return round((float) $this->amount - (float) $this->used_amount, 2);
    }
}
