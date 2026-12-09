<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Billing and delivery address of a business, one row per business.
 */
class BusinessAddress extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'business_address_id';

    protected $guarded = ['business_address_id'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'is_delivery_same_as_billing' => 'boolean',
        ];
    }
}
