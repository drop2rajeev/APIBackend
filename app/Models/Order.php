<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Sale to a customer or walk-in: a held bill (draft) until confirmed, then numbered, stock out and owed by the customer.
 */
class Order extends Model
{
    use RecordsAuthor;

    /** Header columns only people who can see money receive. */
    public const MONEY_FIELDS = ['cost_total', 'commission_total'];

    protected $primaryKey = 'order_id';

    protected $guarded = ['order_id'];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'party_info' => 'array',
            'business_info' => 'array',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'shipping_charge' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'round_off_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'cost_total' => 'decimal:2',
            'commission_total' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'user_id');
    }
}
