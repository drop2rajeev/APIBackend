<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose One line of an order; product name, HSN, unit and cost are frozen at sale.
 */
class OrderItem extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'order_item_id';

    protected $guarded = ['order_item_id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'is_restocked' => 'boolean',
        ];
    }
}
