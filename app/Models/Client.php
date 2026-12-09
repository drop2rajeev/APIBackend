<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose The paying account (tenant) of one owner: account settings only.
 */
class Client extends Model
{
    use RecordsAuthor, SoftDeletes;

    protected $primaryKey = 'client_id';

    protected $guarded = ['client_id'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'trial_used' => 'boolean',
        ];
    }
}
