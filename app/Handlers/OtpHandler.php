<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Otp;
use App\Traits\UsesHandlers;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * @author  Rajeev Prakash
 * @purpose Every one-time code in the app: generate (after the rate limits), check, verify, clear; codes are stored only as a keyed hash. Sending is the caller's job.
 */
#[Singleton]
final class OtpHandler
{
    use UsesHandlers;

    public const string TYPE_ADMIN_LOGIN = 'admin_login';

    public const string TYPE_USER_LOGIN = 'user_login';

    public const string TYPE_VERIFY_EMAIL = 'verify_email';

    public const string TYPE_VERIFY_PHONE = 'verify_phone';

    public const string TYPE_RESET_PASSWORD = 'reset_password';

    public const string TYPE_CONFIRM_ACTION = 'confirm_action';

    /** Every type the app may use, with the words for its message; any other type is refused. Admin and user logins are separate types so one never opens the other. */
    public const array TYPES = [
        self::TYPE_ADMIN_LOGIN => 'admin sign-in',
        self::TYPE_USER_LOGIN => 'sign-in',
        self::TYPE_VERIFY_EMAIL => 'email verification',
        self::TYPE_VERIFY_PHONE => 'mobile verification',
        self::TYPE_RESET_PASSWORD => 'password reset',
        self::TYPE_CONFIRM_ACTION => 'confirmation',
    ];

    public const int DEFAULT_LENGTH = 6;

    public const int MIN_LENGTH = 4;

    public const int MAX_LENGTH = 10;

    /** One new code per recipient and type every 30 s. */
    public const int RESEND_SECONDS = 30;

    /** New codes per recipient and type per hour: caps the SMS bill if someone keeps pressing "Send". */
    public const int MAX_PER_HOUR = 10;

    /** Default validity; generate() accepts 1 to MAX_EXPIRY_MINUTES (e.g. 30 for an email-verification code). */
    public const int EXPIRY_MINUTES = 5;

    public const int MAX_EXPIRY_MINUTES = 1440;

    /** Wrong codes allowed across all live codes of one recipient and type before they are all voided. */
    public const int MAX_ATTEMPTS = 5;

    /** Days a spent code is kept (who asked when) before deleteOldOtps(); APP_SETTINGS.retention.otps_days overrides. */
    public const int CLEANUP_DAYS = 10;

    /**
     * @author  Rajeev Prakash
     * @purpose New code for $recipient (the email or phone the person types back) after both rate limits pass; earlier live codes keep working until used or expired.
     * @throws Exception 422 unknown type / bad length or expiry / empty recipient, 429 asked again within RESEND_SECONDS or over MAX_PER_HOUR
     */
    public function generate(string $recipient, string $otpType, int $length = self::DEFAULT_LENGTH, int $expiryMinutes = self::EXPIRY_MINUTES): string
    {
        $recipient = $this->normalise($recipient);
        $this->assertType($otpType);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new Exception('A one-time code must be ' . self::MIN_LENGTH . ' to ' . self::MAX_LENGTH . ' digits long.', 422);
        }

        if ($expiryMinutes < 1 || $expiryMinutes > self::MAX_EXPIRY_MINUTES) {
            throw new Exception('A one-time code must expire within 1 to ' . self::MAX_EXPIRY_MINUTES . ' minutes.', 422);
        }

        $hourKey = $this->key('hour', $recipient, $otpType);

        if (RateLimiter::tooManyAttempts($hourKey, self::MAX_PER_HOUR)) {
            throw new Exception('Too many codes asked for. Please try again in ' . max(1, (int) ceil(RateLimiter::availableIn($hourKey) / 60)) . ' minute(s).', 429);
        }

        // Atomic gate: two requests at the same moment cannot both pass the 30-second rule.
        if (! Cache::add($this->key('cooldown', $recipient, $otpType), true, self::RESEND_SECONDS)) {
            throw new Exception('Please wait ' . max(1, $this->secondsUntilNextOtp($recipient, $otpType)) . ' seconds before asking for another code.', 429);
        }

        RateLimiter::hit($hourKey, 3600);
        $otp = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);

        Otp::query()->create([
            'recipient' => $recipient,
            'type' => $otpType,
            'code' => $this->hash($recipient, $otpType, $otp),
            'expires_at' => now()->addMinutes($expiryMinutes),
            'ip_address' => request()?->ip(),
        ]);

        return $otp;
    }

    /** Seconds before generate() accepts this recipient and type again; 0 when it already does (drives the resend countdown). */
    public function secondsUntilNextOtp(string $recipient, string $otpType): int
    {
        $last = Otp::query()->where('recipient', $this->normalise($recipient))->where('type', $otpType)->max('created_at');

        return $last === null ? 0 : max(0, self::RESEND_SECONDS - (int) now()->diffInSeconds($last, true));
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Whether $otp is a live code for this recipient and type, without using it up (e.g. step 1 of a form); a wrong code still counts towards MAX_ATTEMPTS.
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided)
     */
    public function isValid(string $recipient, string $otpType, string $otp): bool
    {
        return $this->findLiveOtp($this->normalise($recipient), $otpType, $otp) !== null;
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Check $otp like isValid(); when it matches and $clear is true, every live code of this recipient and type is used up, so it works once.
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided)
     */
    public function verify(string $recipient, string $otpType, string $otp, bool $clear = true): bool
    {
        $recipient = $this->normalise($recipient);
        $otpId = $this->findLiveOtp($recipient, $otpType, $otp);

        if ($otpId === null) {
            return false;
        }

        // The used_at condition makes two simultaneous submits of one code succeed only once.
        if ($clear && Otp::query()->whereKey($otpId)->whereNull('used_at')->update(['used_at' => now()]) === 0) {
            return false;
        }

        if ($clear) {
            $this->clear($recipient, $otpType);
        }

        return true;
    }

    /** Void every live code of this recipient and type (e.g. after the action they were for is done); returns how many. */
    public function clear(string $recipient, string $otpType): int
    {
        return $this->liveOtps($this->normalise($recipient), $otpType)->update(['used_at' => now()]);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose otp:cleanup: delete codes older than APP_SETTINGS.retention.otps_days (default 10) that can no longer be used (expired or used), 1000 per batch.
     * @return int rows deleted
     */
    public function deleteOldOtps(): int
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

    /** @throws Exception 422 unknown type, 429 too many wrong codes */
    private function findLiveOtp(string $recipient, string $otpType, string $otp): ?int
    {
        $this->assertType($otpType);

        if ((int) $this->liveOtps($recipient, $otpType)->sum('attempts') >= self::MAX_ATTEMPTS) {
            $this->clear($recipient, $otpType);
            throw new Exception('Too many wrong codes. Please ask for a new one.', 429);
        }

        // Any allowed length: the hash matches only the exact code, so a 6-digit guess never fits an 8-digit code.
        $otp = preg_replace('/\D/', '', $otp);
        $otpId = preg_match('/^\d{' . self::MIN_LENGTH . ',' . self::MAX_LENGTH . '}$/', $otp) === 1
            ? $this->liveOtps($recipient, $otpType)->where('code', $this->hash($recipient, $otpType, $otp))->value('otp_id')
            : null;

        if ($otpId === null) {
            // A wrong code is counted on the newest live code.
            $this->liveOtps($recipient, $otpType)->latest('otp_id')->limit(1)->increment('attempts');
        }

        return $otpId;
    }

    private function liveOtps(string $recipient, string $otpType): Builder
    {
        return Otp::query()->where('recipient', $recipient)->where('type', $otpType)->whereNull('used_at')->where('expires_at', '>', now());
    }

    /** @throws Exception 422 when the type is not one of TYPES */
    private function assertType(string $otpType): void
    {
        if (! array_key_exists($otpType, self::TYPES)) {
            throw new Exception("Unknown OTP type [{$otpType}].", 422);
        }
    }

    /** @throws Exception 422 for an empty recipient */
    private function normalise(string $recipient): string
    {
        $recipient = mb_strtolower(str_replace(' ', '', trim($recipient)));

        return $recipient !== '' ? $recipient : throw new Exception('An OTP needs a recipient (email or phone).', 422);
    }

    /** Keyed with the app key and bound to recipient + type, so a leaked table cannot be brute-forced offline or a code reused for another purpose. */
    private function hash(string $recipient, string $otpType, string $otp): string
    {
        return hash_hmac('sha256', "{$recipient}|{$otpType}|{$otp}", (string) config('app.key'));
    }

    private function key(string $name, string $recipient, string $otpType): string
    {
        return "otp:{$name}:" . hash('sha256', "{$recipient}|{$otpType}");
    }
}
