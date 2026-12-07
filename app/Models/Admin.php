<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\URL;

/**
 * @author  Rajeev Prakash
 * @purpose Super admin login for the web panel only (session guard "admin"); never issued API tokens; email must be verified.
 */
#[Fillable(['name', 'email', 'phone', 'password', 'is_active'])]
#[Hidden(['password'])]
class Admin extends Authenticatable implements MustVerifyEmail
{
    use Notifiable;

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

    public function endSessions(): void
    {
        AdminSession::query()->where('user_id', $this->admin_id)->delete();
    }

    /** Saved lowercase and trimmed; the DB CHECK constraint rejects any capital letter. */
    protected function email(): Attribute
    {
        return Attribute::set(static fn (string $value): string => mb_strtolower(trim($value)));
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

    /** The reset link must open the admin panel's form, not the user one. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new class($token) extends ResetPassword
        {
            protected function resetUrl($notifiable): string
            {
                return route('admin.password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()]);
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
