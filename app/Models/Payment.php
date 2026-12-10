<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Money in or out, insert-only: a mistake is undone by a reversal row in the opposite direction.
 */
class Payment extends Model
{
    use RecordsAuthor;

    public const METHODS = [
        'cash' => 'Cash',
        'upi' => 'UPI',
        'card' => 'Card',
        'bank' => 'Bank transfer',
        'gateway' => 'Payment link',
        'credit_note' => 'Credit note',
        'other' => 'Other',
    ];

    /** Methods a person types; payment links and credit notes are written by their own modules. */
    public const TYPED_METHODS = ['cash', 'upi', 'card', 'bank', 'other'];

    protected $primaryKey = 'payment_id';

    protected $guarded = ['payment_id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'user_id');
    }
}
