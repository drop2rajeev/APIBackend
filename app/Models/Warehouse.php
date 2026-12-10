<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Stock location of a business; "Main" is created with every business.
 */
class Warehouse extends Model
{
    use RecordsAuthor, SoftDeletes;

    protected $primaryKey = 'warehouse_id';

    protected $guarded = ['warehouse_id'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
