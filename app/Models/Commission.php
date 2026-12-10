<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Commission on one order to one party: pending until the order is fully paid, then owed to the party, then paid out; money data only.
 */
class Commission extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'commission_id';

    protected $guarded = ['commission_id'];

    protected function casts(): array
    {
        return [
            'base_amount' => 'decimal:2',
            'commission_rate' => 'decimal:2',
            'commission_amount' => 'decimal:2',
        ];
    }
}
