<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose One line of a purchase; landed_cost is fixed when the purchase is received.
 */
class PurchaseItem extends Model
{
    use RecordsAuthor;

    /** Line columns only people who can see money receive. */
    public const MONEY_FIELDS = ['unit_price', 'tax_amount', 'line_total', 'landed_cost'];

    protected $primaryKey = 'purchase_item_id';

    protected $guarded = ['purchase_item_id'];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'landed_cost' => 'decimal:2',
        ];
    }
}
