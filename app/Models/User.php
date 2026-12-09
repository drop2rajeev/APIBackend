<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @author  Rajeev Gupta
 *
 * @purpose A person of the client / employee portals; one sign-in even when they are both.
 */
#[Hidden(['password'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    /** The Automated System account, inserted first by ApplicationDataSeeder::defaultAdminAndUser() as row 1; every created_by / updated_by defaults to it. */
    public const AUTOMATED_SYSTEM_ID = 1;

    protected $primaryKey = 'user_id';

    protected $guarded = ['user_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'date_of_birth' => 'date',
            'anniversary' => 'date',
            'password' => 'hashed',
        ];
    }
}
