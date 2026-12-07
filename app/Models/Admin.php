<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\LowercaseAttributes;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\URL;
use Laravel\Passport\Passport;

/**
 * @author  Rajeev Prakash
 * @purpose Super admin login for the web panel only (session guard "admin"); never issued API tokens; email must be verified.
 */
#[Fillable(['name', 'email', 'phone', 'password', 'is_active'])]
#[Hidden(['password'])]
class Admin extends Authenticatable implements MustVerifyEmail
{
    use LowercaseAttributes, Notifiable;

    /** @var list<string> */
    protected array $lowercase = ['email'];

    /** @var string */
    protected $primaryKey = 'admin_id';

    /** @var string|null */
    protected $rememberTokenName = null;

    protected static function booted(): void
    {
        // Deactivation or deletion ends every open panel session at once, so a later reactivation can never revive one.
        static::updated(static fn (self $admin) => $admin->wasChanged('is_active') && ! $admin->is_active ? $admin->endSessions() : null);
        static::deleted(static fn (self $admin) => $admin->endSessions());
    }

    /** Ends every panel session and API sign-in of this admin (only tokens of admins-provider apps: a users-app token with the same id is someone else). */
    public function endSessions(): void
    {
        AdminSession::query()->where('user_id', $this->admin_id)->delete();
        $tokens = Passport::token()->newQuery()->where('user_id', $this->admin_id)->where('revoked', false)->whereHas('client', fn ($q) => $q->where('provider', 'admins'));
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);
    }

    /** The verification link must open the admin panel's route, not the user one; valid 60 minutes. */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new class extends VerifyEmail
        {
            protected function verificationUrl($notifiable): string
            {
                return URL::temporarySignedRoute('admin.verification.verify', now()->addMinutes(60), [
                    'id' => $notifiable->getKey(),
                    'hash' => sha1($notifiable->getEmailForVerification()),
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'email_verified_at' => 'datetime',
        ];
    }
}
