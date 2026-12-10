<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose One expense of a business (rent, salary, freight …), paid at once; money data, soft-deleted.
 */
class Expense extends Model
{
    use RecordsAuthor, SoftDeletes;

    public const TYPES = ['stock' => 'Stock', 'salary' => 'Salary', 'business' => 'Running the business', 'other' => 'Other'];

    /** Offered while typing a category until the business has its own. */
    public const SUGGESTED_CATEGORIES = ['Rent', 'Electricity', 'Internet', 'Freight', 'Packing', 'Repairs', 'Salary', 'Travel'];

    protected $primaryKey = 'expense_id';

    protected $guarded = ['expense_id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'expense_date' => 'date:Y-m-d',
        ];
    }
}
