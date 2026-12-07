<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Admin;
use App\Models\Otp;
use App\Models\User;
use App\Traits\UsesHandlers;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/**
 * @author  Rajeev Prakash
 * @purpose Every one-time code in the app (all types below), for admins and users: send by email / SMS, verify, void; codes are stored only as a keyed hash.
 */
#[Singleton]
final class OtpHandler
{
    use UsesHandlers;

    public const string TYPE_LOGIN = 'login';

    public const string TYPE_VERIFY_EMAIL = 'verify_email';

    public const string TYPE_VERIFY_PHONE = 'verify_phone';

    public const string TYPE_RESET_PASSWORD = 'reset_password';

    public const string TYPE_CONFIRM_ACTION = 'confirm_action';

    /** Every type the app may send, with the words used in the message; send() and verify() refuse anything else. */
    public const array TYPES = [
        self::TYPE_LOGIN => 'sign-in',
        self::TYPE_VERIFY_EMAIL => 'email verification',
        self::TYPE_VERIFY_PHONE => 'mobile verification',
        self::TYPE_RESET_PASSWORD => 'password reset',
        self::TYPE_CONFIRM_ACTION => 'confirmation',
    ];

    public const string CHANNEL_EMAIL = 'email';

    public const string CHANNEL_SMS = 'sms';

    /** Code length when the caller does not ask for one; send() accepts MIN_LENGTH to MAX_LENGTH digits (e.g. 8 for a password step). */
    public const int DEFAULT_LENGTH = 6;

    public const int MIN_LENGTH = 4;

    public const int MAX_LENGTH = 10;

    public const int RESEND_SECONDS = 30;

    public const int EXPIRY_MINUTES = 5;

    /** Days a spent code is kept (for the audit of who asked when) before otp:cleanup deletes it; APP_SETTINGS.retention.otps_days overrides. */
    public const int CLEANUP_DAYS = 10;

    /** Wrong codes allowed across all live codes of one type before they are all voided. */
    public const int MAX_ATTEMPTS = 5;

    /**
     * @author  Rajeev Prakash
     * @purpose Channels a code of this type can go out on for this owner: email / mobile verification are fixed, login follows LOGIN.otp per platform, SMS only when configured and the owner has a phone.
     * @return array<int, string>
     */
    public function channels(Model $owner, string $type): array
    {
        $this->assertType($type);

        $wanted = match ($type) {
            self::TYPE_VERIFY_EMAIL => [self::CHANNEL_EMAIL],
            self::TYPE_VERIFY_PHONE => [self::CHANNEL_SMS],
            self::TYPE_LOGIN => array_keys(array_filter((array) $this->systemConfig->setting('LOGIN', 'otp.' . $this->ownerType($owner), []))),
            default => [self::CHANNEL_EMAIL, self::CHANNEL_SMS],
        };

        return array_values(array_filter($wanted, fn (string $channel): bool => match ($channel) {
            self::CHANNEL_EMAIL => filled($owner->email),
            self::CHANNEL_SMS => filled($owner->phone) && $this->smsHandler->isReady(),
            default => false,
        }));
    }

    /** Whether OTP sign-in is switched on for a platform (admin / user) on any channel; drives the "sign in with a code" link. */
    public function loginEnabled(string $ownerType): bool
    {
        $channels = array_filter((array) $this->systemConfig->setting('LOGIN', "otp.{$ownerType}", []));

        return isset($channels[self::CHANNEL_EMAIL]) || (isset($channels[self::CHANNEL_SMS]) && $this->smsHandler->isReady());
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Create a code of $length digits (default 6), store its hash and queue the delivery; earlier live codes of the same type keep working until used or expired.
     * @return int seconds before another code may be requested
     * @throws Exception 422 unknown type / channel not available / length outside 4–10, 429 asked again within RESEND_SECONDS
     */
    public function send(Model $owner, string $type, string $channel, int $length = self::DEFAULT_LENGTH): int
    {
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new Exception('A one-time code must be ' . self::MIN_LENGTH . ' to ' . self::MAX_LENGTH . ' digits long.', 422);
        }

        if (! in_array($channel, $this->channels($owner, $type), true)) {
            throw new Exception("A {$this->label($type)} code cannot be sent by {$channel} for this account.", 422);
        }

        // Atomic gate: two requests at the same moment cannot both pass the 30-second rule.
        if (! Cache::add($this->cooldownKey($owner, $type), true, self::RESEND_SECONDS)) {
            throw new Exception('Please wait ' . max(1, $this->secondsUntilResend($owner, $type)) . ' seconds before asking for another code.', 429);
        }

        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);

        Otp::query()->create([
            'owner_type' => $this->ownerType($owner),
            'owner_id' => $owner->getKey(),
            'otp_type' => $type,
            'channel' => $channel,
            'code_hash' => $this->hash($owner, $type, $code),
            'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
            'ip_address' => request()?->ip(),
        ]);

        // Queued with the code encrypted, so the plain code is never in the jobs table or a failed-job payload.
        $destination = $channel === self::CHANNEL_EMAIL ? (string) $owner->email : (string) $owner->phone;
        $encrypted = Crypt::encryptString($code);
        dispatch(static fn () => app(self::class)->deliver($channel, $destination, $type, $encrypted))->onQueue('notifications');

        return self::RESEND_SECONDS;
    }

    public function secondsUntilResend(Model $owner, string $type): int
    {
        $last = Otp::query()->where('owner_type', $this->ownerType($owner))->where('owner_id', $owner->getKey())->where('otp_type', $type)->max('created_at');

        return $last === null ? 0 : max(0, self::RESEND_SECONDS - (int) now()->diffInSeconds($last, true));
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Accept any live code of this type for this owner, once: the matching code is used and every other live code of the type is voided.
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided; ask for a new one)
     */
    public function verify(Model $owner, string $type, string $code): bool
    {
        $this->assertType($type);
        $live = fn (): Builder => Otp::query()->where('owner_type', $this->ownerType($owner))->where('owner_id', $owner->getKey())
            ->where('otp_type', $type)->whereNull('used_at')->where('expires_at', '>', now());

        if ($live()->sum('attempts') >= self::MAX_ATTEMPTS) {
            $live()->update(['used_at' => now()]);
            throw new Exception('Too many wrong codes. Please ask for a new one.', 429);
        }

        // Any allowed length: the hash matches only the exact code that was sent, so a 6-digit guess never fits an 8-digit code.
        $otpId = preg_match('/^\d{' . self::MIN_LENGTH . ',' . self::MAX_LENGTH . '}$/', $code) === 1 ? $live()->where('code_hash', $this->hash($owner, $type, $code))->value('otp_id') : null;

        // Wrong code: counted on the newest live code; the condition on used_at makes a double submit count once.
        if ($otpId === null || Otp::query()->whereKey($otpId)->whereNull('used_at')->update(['used_at' => now()]) === 0) {
            $live()->latest('otp_id')->limit(1)->increment('attempts');

            return false;
        }

        $live()->update(['used_at' => now()]);

        return true;
    }

    /**
     * @author  Rajeev Prakash
     * @purpose otp:cleanup: delete codes older than APP_SETTINGS.retention.otps_days (default 10) that can no longer be used (expired or used), 1000 per batch.
     * @return int rows deleted
     */
    public function cleanup(): int
    {
        $before = now()->subDays(max(1, (int) $this->systemConfig->setting('APP_SETTINGS', 'retention.otps_days', self::CLEANUP_DAYS)));
        $deleted = 0;

        do {
            $ids = Otp::query()->where('created_at', '<', $before)
                ->where(fn (Builder $q) => $q->where('expires_at', '<', now())->orWhereNotNull('used_at'))
                ->orderBy('otp_id')->limit(1000)->pluck('otp_id');
            $deleted += $ids->isEmpty() ? 0 : Otp::query()->whereKey($ids)->delete();
        } while ($ids->count() === 1000);

        return $deleted;
    }

    /** Worker side of send(): decrypts and delivers the code directly, not via NotificationHandler, so it is never stored in notifications; an exception fails the job so it shows under Queue jobs → Failed. */
    public function deliver(string $channel, string $destination, string $type, string $encryptedCode): void
    {
        $code = Crypt::decryptString($encryptedCode);
        $message = "{$code} is your " . config('app.name') . " {$this->label($type)} code. It expires in " . self::EXPIRY_MINUTES . ' minutes. Never share it with anyone.';

        if ($channel === self::CHANNEL_SMS) {
            $this->smsHandler->send($destination, $message);

            return;
        }

        Mail::raw($message, static fn ($mail) => $mail->to($destination)->subject('Your ' . config('app.name') . ' code: ' . $code));
    }

    /** @throws Exception 422 when the type is not one of TYPES */
    private function assertType(string $type): void
    {
        if (! array_key_exists($type, self::TYPES)) {
            throw new Exception("Unknown OTP type [{$type}].", 422);
        }
    }

    private function label(string $type): string
    {
        return self::TYPES[$type] ?? $type;
    }

    /** @throws Exception 422 for a model that cannot own a code */
    private function ownerType(Model $owner): string
    {
        return match (true) {
            $owner instanceof Admin => 'admin',
            $owner instanceof User => 'user',
            default => throw new Exception('Only admins and users can receive a one-time code.', 422),
        };
    }

    /** Keyed with the app key and bound to owner + type, so a leaked table cannot be brute-forced offline or a code reused elsewhere. */
    private function hash(Model $owner, string $type, string $code): string
    {
        return hash_hmac('sha256', "{$this->ownerType($owner)}:{$owner->getKey()}:{$type}:{$code}", (string) config('app.key'));
    }

    private function cooldownKey(Model $owner, string $type): string
    {
        return "otp:cooldown:{$this->ownerType($owner)}:{$owner->getKey()}:{$type}";
    }
}
