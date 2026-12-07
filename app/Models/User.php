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

    protected $primaryKey = 'user_id';

    protected $guarded = ['user_id'];

    /** By email or phone in one indexed lookup; a phone counts only once verified. */
    public static function findUser(string $emailOrPhone): ?self
    {
        [$column, $value] = signInColumn($emailOrPhone) ?? [null, null];

        if ($column === null) {
            return null;
        }

        $person = self::query()->where($column, $value)->first();

        return $column === 'phone' && $person?->phone_verified_at === null ? null : $person;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'date_of_birth' => 'date',
            'anniversary' => 'date',
            'password' => 'hashed',
        ];
    }
}
