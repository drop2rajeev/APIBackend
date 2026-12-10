<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Insert-only stock ledger row: one per stock in / out, with the balance after it and the unit cost at that moment.
 */
class StockMovement extends Model
{
    use RecordsAuthor;

    public const TYPES = [
        'opening' => 'Opening stock',
        'purchase' => 'Purchase',
        'sale' => 'Sale',
        'purchase_return' => 'Purchase return',
        'sale_return' => 'Sale return',
        'adjustment' => 'Adjustment',
        'transfer_out' => 'Transfer out',
        'transfer_in' => 'Transfer in',
    ];

    /** Why a person adjusted stock by hand; saved at the start of the remarks. */
    public const ADJUSTMENT_REASONS = [
        'damage' => 'Damaged',
        'expiry' => 'Expired',
        'count' => 'Stock count',
        'other' => 'Other',
    ];

    protected $primaryKey = 'stock_movement_id';

    protected $guarded = ['stock_movement_id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'balance_quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'user_id');
    }
}
