<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose Laravel's database session rows; only the admin panel uses sessions (the API is token-based), so user_id is an admins.admin_id.
 */
class AdminSession extends Model
{
    protected $table = 'sessions';

    /** @var string */
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;
}
