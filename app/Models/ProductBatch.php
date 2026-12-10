<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose One batch of a batch-tracked product in one warehouse, with its expiry and exact cost.
 */
class ProductBatch extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'product_batch_id';

    protected $guarded = ['product_batch_id'];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'mrp' => 'decimal:2',
        ];
    }
}
