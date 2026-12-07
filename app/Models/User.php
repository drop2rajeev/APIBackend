<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\LowercaseAttributes;
use App\Traits\UniqueCode;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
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
#[Fillable(['name', 'email', 'username', 'phone', 'date_of_birth', 'gender', 'anniversary_date', 'password', 'referrer_user_id', 'is_active', 'created_by', 'updated_by'])]
#[Hidden(['password'])]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, LowercaseAttributes, Notifiable, SoftDeletes, UniqueCode;

    /** Rules for a username typed at sign-up or in the profile (the DB keeps it unique and lowercase). */
    /** Names nobody may take, so a username never passes for staff of the platform. */
    private const string RESERVED_USERNAMES = 'admin,administrator,root,support,help,api,system,owner,billing,security,bizdesk';

    public const array USERNAME_RULES = ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z][a-z0-9._]*[a-z0-9]$/', 'not_regex:/[._]{2}/', 'not_in:' . self::RESERVED_USERNAMES];

    /** @var list<string> */
    protected array $lowercase = ['email', 'username'];

    /** @var string */
    protected $primaryKey = 'user_id';

    /** @var string|null */
    protected $rememberTokenName = null;

    protected static function booted(): void
    {
        self::lockCodes(['referral_code' => 10]);
        static::creating(static function (self $user): void {
            $user->username ??= self::newUsername((string) $user->name, (string) $user->email);
        });
        // Who referred whom is recorded once at sign-up and never rewritten.
        static::updating(static function (self $user): void {
            if ($user->isDirty('referrer_user_id') && $user->getOriginal('referrer_user_id') !== null) {
                throw new \LogicException('referrer_user_id never changes once set.');
            }
        });
    }

    /** Suggested from the name (rakesh.sharma), else the email; one query finds every taken variant, then the first free number is picked in memory. */
    public static function newUsername(string $name, string $email = ''): string
    {
        $slug = static fn (string $text): string => trim(substr((string) preg_replace(['/[^a-z0-9]+/', '/^[^a-z]+/'], ['.', ''], self::lower($text)), 0, 24), '.');
        $base = $slug($name) ?: $slug(strstr($email, '@', true) ?: $email);
        $base = strlen($base) >= 3 ? $base : 'user' . $base;

        $taken = array_flip(self::withTrashed()->where('username', 'like', $base . '%')->pluck('username')->all());
        if (! isset($taken[$base]) && ! in_array($base, explode(',', self::RESERVED_USERNAMES), true)) {
            return $base;
        }
        for ($n = 2; isset($taken[$base . $n]); $n++);

        return $base . $n;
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
