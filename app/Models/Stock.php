<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Stock of one product in one warehouse; is_low_stock is calculated by the database.
 */
class Stock extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'stock_id';

    protected $guarded = ['stock_id', 'is_low_stock'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'low_stock_quantity' => 'decimal:3',
            'is_low_stock' => 'boolean',
        ];
    }
}
