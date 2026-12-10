<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use App\Traits\UniqueCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose A client's shop; business_code is system-generated (UniqueCode) and never changes.
 */
class Business extends Model
{
    use RecordsAuthor, SoftDeletes, UniqueCode;

    /** Kinds a client picks from; the key is stored. */
    public const BUSINESS_TYPES = [
        'general' => 'General store',
        'pharmacy' => 'Pharmacy',
        'electrical' => 'Electrical',
        'furniture' => 'Furniture',
        'cafe' => 'Cafe / restaurant',
        'other' => 'Other',
    ];

    /** GST state / UT codes (first two digits of a GSTIN) => name. */
    public const GST_STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand', '06' => 'Haryana',
        '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam',
        '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep',
        '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana',
        '37' => 'Andhra Pradesh', '38' => 'Ladakh',
    ];

    protected $primaryKey = 'business_id';

    protected $guarded = ['business_id'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'is_active' => 'boolean',
            'subscription_ends_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        self::lockCodes(['business_code' => 10]);
    }

    /** @return HasMany<Warehouse, $this> */
    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class, 'business_id', 'business_id');
    }

    /** @return HasOne<BusinessAddress, $this> */
    public function address(): HasOne
    {
        return $this->hasOne(BusinessAddress::class, 'business_id', 'business_id');
    }
}
