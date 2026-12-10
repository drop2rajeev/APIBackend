<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Product of a business; cost_price and total_stock_quantity change only through StockService, in the same transaction as the stock row.
 */
class Product extends Model
{
    use RecordsAuthor, SoftDeletes;

    /** GST rates a product can carry, in percent. */
    public const TAX_RATES = [0, 0.25, 3, 5, 12, 18, 28, 40];

    /** Columns only people who can see money receive. */
    public const MONEY_FIELDS = ['cost_price'];

    protected $primaryKey = 'product_id';

    protected $guarded = ['product_id'];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'mrp' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'total_stock_quantity' => 'decimal:3',
            'track_batch' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** In-store EAN-13: "2" + the id padded to 11 digits + the check digit; prefix 2 is reserved for in-store codes, so it never clashes with a maker's. */
    public static function storeBarcode(int $productId): string
    {
        $digits = '2'.str_pad((string) $productId, 11, '0', STR_PAD_LEFT);

        $sum = 0;
        foreach (str_split($digits) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 1 : 3);
        }

        return $digits.((10 - $sum % 10) % 10);
    }
}
