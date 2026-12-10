<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Billing / delivery address of a party; exactly one is the default once any exists.
 */
class PartyAddress extends Model
{
    use RecordsAuthor;

    public const FIELDS = [
        'label', 'contact_phone', 'address_line1', 'address_line2', 'city', 'state_code',
        'pincode', 'country_code', 'is_billing', 'is_delivery', 'is_default',
    ];

    protected $primaryKey = 'party_address_id';

    protected $guarded = ['party_address_id'];

    protected function casts(): array
    {
        return [
            'is_billing' => 'boolean',
            'is_delivery' => 'boolean',
            'is_default' => 'boolean',
        ];
    }
}
