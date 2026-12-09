<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\CachedModel;
use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Countries for business and warehouse addresses (master data).
 */
class Country extends Model
{
    use CachedModel, RecordsAuthor;

    protected $primaryKey = 'country_id';

    protected $guarded = ['country_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
