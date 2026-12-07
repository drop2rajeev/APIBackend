<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Super admin of the admin panel; created from the console only.
 */
#[Hidden(['password'])]
class Admin extends Authenticatable
{
    use HasApiTokens;

    protected $primaryKey = 'admin_id';

    protected $guarded = ['admin_id'];

    /** Admins share password_reset_tokens with users, so their key is prefixed: the same email may be both. */
    public function getEmailForPasswordReset(): string
    {
        return 'admin:'.$this->email;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }
}
