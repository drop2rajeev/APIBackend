<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose The tax invoice of a confirmed order: numbered per business per type, printed from the order snapshot, cancelled (never edited) with its order.
 */
class Invoice extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'invoice_id';

    protected $guarded = ['invoice_id'];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d',
            'grand_total' => 'decimal:2',
            'export_details' => 'array',
        ];
    }
}
