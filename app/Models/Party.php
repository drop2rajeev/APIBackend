<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Customer, supplier and / or referrer of a business; balance_amount moves only with orders, purchases and payments.
 */
class Party extends Model
{
    use RecordsAuthor, SoftDeletes;

    protected $primaryKey = 'party_id';

    protected $guarded = ['party_id', 'balance_amount'];

    protected function casts(): array
    {
        return [
            'is_customer' => 'boolean',
            'is_supplier' => 'boolean',
            'is_referrer' => 'boolean',
            'balance_amount' => 'decimal:2',
        ];
    }
}
