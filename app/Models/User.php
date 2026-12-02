<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @author  Rajeev Prakash
 * @purpose One login per person; owns client accounts (clients.owner_user_id) and/or works in businesses (business_users). Email must be verified.
 */
#[Fillable(['name', 'email', 'phone', 'date_of_birth', 'gender', 'anniversary_date', 'password', 'referrer_user_id', 'is_active', 'created_by', 'updated_by'])]
#[Hidden(['password'])]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /** @var string */
    protected $primaryKey = 'user_id';

    /** @var string|null */
    protected $rememberTokenName = null;

    protected static function booted(): void
    {
        static::creating(static function (self $user): void {
            $user->referral_code ??= self::newReferralCode();
        });
    }

    /** 10 unambiguous characters (no 0/O/1/I), unique across users. */
    public static function newReferralCode(): string
    {
        do {
            $code = substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZ23456789', 2)), 0, 10);
        } while (self::withTrashed()->where('referral_code', $code)->exists());

        return $code;
    }

    /** Saved lowercase and trimmed; the DB CHECK constraint rejects any capital letter. */
    protected function email(): Attribute
    {
        return Attribute::set(static fn (string $value): string => mb_strtolower(trim($value)));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'date_of_birth' => 'date',
            'anniversary_date' => 'date',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }
}
