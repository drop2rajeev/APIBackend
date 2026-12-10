<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Purchase from a supplier: a draft until received, then numbered, stocked at landed cost and owed to the supplier.
 */
class Purchase extends Model
{
    use RecordsAuthor;

    /** Header columns only people who can see money receive. */
    public const MONEY_FIELDS = ['subtotal', 'discount_amount', 'other_charges_amount', 'tax_total', 'grand_total', 'paid_amount', 'payment_status'];

    protected $primaryKey = 'purchase_id';

    protected $guarded = ['purchase_id'];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'party_info' => 'array',
            'business_info' => 'array',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'other_charges_amount' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
        ];
    }

    /** @return HasMany<PurchaseItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class, 'purchase_id', 'purchase_id');
    }
}
