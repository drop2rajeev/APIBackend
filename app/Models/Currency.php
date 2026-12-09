<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\CachedModel;
use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Currencies a client can work in (master data).
 */
class Currency extends Model
{
    use CachedModel, RecordsAuthor;

    protected $primaryKey = 'currency_id';

    protected $guarded = ['currency_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
