<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Otp;
use App\Traits\DeletesInBatches;
use App\Traits\UsesHandlers;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * @author  Rajeev Prakash
 * @purpose Every one-time code in the app: generate (after the rate limits), check, verify, clear, and two-step verification ids; codes and ids are stored only as a keyed hash. Sending is the caller's job.
 */
#[Singleton]
final class OtpHandler
{
    use DeletesInBatches, UsesHandlers;

    public const string TYPE_ADMIN_LOGIN = 'admin_login';

    public const string TYPE_ADMIN_RESET_PASSWORD = 'admin_reset_password';

    public const string TYPE_USER_LOGIN = 'user_login';

    public const string TYPE_VERIFY_EMAIL = 'verify_email';

    public const string TYPE_VERIFY_PHONE = 'verify_phone';

    public const string TYPE_RESET_PASSWORD = 'reset_password';

    public const string TYPE_CONFIRM_ACTION = 'confirm_action';

    /** Every type the app may use, with the words for its message; any other type is refused. Admin and user logins are separate types so one never opens the other. */
    public const array TYPES = [
        self::TYPE_ADMIN_LOGIN => 'admin sign-in',
        self::TYPE_ADMIN_RESET_PASSWORD => 'admin password reset',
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

    /** Minutes a verification_id stays usable for step 2 after verifyForNextStep() accepted its code. */
    public const int VERIFICATION_MINUTES = 10;

    /** Days a spent code is kept (who asked when) before deleteOldOtps(); APP_SETTINGS.retention.otps_days overrides. */
    public const int CLEANUP_DAYS = 10;

    /**
     * @author  Rajeev Prakash
     * @purpose New code for $recipient (the email or phone the person types back) after both rate limits pass: send the code, return the verification_id (UUID) to the app for a two-step action; earlier live codes keep working until used or expired.
     * @return array{code: string, verification_id: string}
     * @throws Exception 422 unknown type / bad length or expiry / empty recipient, 429 asked again within RESEND_SECONDS or over MAX_PER_HOUR
     */
    public function generate(string $recipient, string $otpType, int $length = self::DEFAULT_LENGTH, int $expiryMinutes = self::EXPIRY_MINUTES): array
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
        // The value is when the cooldown ends, so the countdown is read from the cache, never the DB.
        if (! Cache::add($this->key('cooldown', $recipient, $otpType), now()->addSeconds(self::RESEND_SECONDS)->getTimestamp(), self::RESEND_SECONDS)) {
            throw new Exception('Please wait ' . max(1, $this->secondsUntilNextOtp($recipient, $otpType)) . ' seconds before asking for another code.', 429);
        }

        RateLimiter::hit($hourKey, 3600);
        $otp = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
        $verificationId = (string) Str::uuid();

        Otp::query()->create([
            'recipient' => $recipient,
            'type' => $otpType,
            'code_hash' => $this->hash($recipient, $otpType, $otp),
            'verification_signature' => $this->verificationSignature($recipient, $otpType, $verificationId),
            'expires_at' => now()->addMinutes($expiryMinutes),
            'ip_address' => request()?->ip(),
        ]);

        return ['code' => $otp, 'verification_id' => $verificationId];
    }

    /** Seconds before generate() accepts this recipient and type again; 0 when it already does (drives the resend countdown). */
    public function secondsUntilNextOtp(string $recipient, string $otpType): int
    {
        $cooldownEndsAt = (int) Cache::get($this->key('cooldown', $this->normalise($recipient), $otpType), 0);

        return max(0, $cooldownEndsAt - now()->getTimestamp());
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Whether $otp is a live code for this recipient and type, without using it up (e.g. step 1 of a form); a wrong code still counts towards MAX_ATTEMPTS.
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided)
     */
    public function isValid(string $recipient, string $otpType, string $otp): bool
    {
        return $this->matchLiveOtp($this->normalise($recipient), $otpType, $otp)[0] !== null;
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Check $otp like isValid(); when it matches and $clear is true, every live code of this recipient and type is used up, so it works once.
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided)
     */
    public function verify(string $recipient, string $otpType, string $otp, bool $clear = true): bool
    {
        [$otpId, $liveIds] = $this->matchLiveOtp($this->normalise($recipient), $otpType, $otp);

        if ($otpId === null || ! $clear) {
            return $otpId !== null;
        }

        // A one-step use also spends the verification_id, so it can never be replayed into a two-step action.
        return $this->useMatchedOtp($otpId, $liveIds, ['verified_at' => now(), 'verification_used_at' => now()]);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Step 1 of a two-step action (e.g. sign-up: verify the mobile, then register): true when $otp is the code of this verification_id; the code is used up, the id becomes usable once for step 2.
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided)
     */
    public function verifyForNextStep(string $recipient, string $otpType, string $verificationId, string $otp): bool
    {
        $recipient = $this->normalise($recipient);
        $signature = Str::isUuid($verificationId) ? $this->verificationSignature($recipient, $otpType, $verificationId) : '';
        [$otpId, $liveIds] = $this->matchLiveOtp($recipient, $otpType, $otp, $signature);

        return $otpId !== null && $this->useMatchedOtp($otpId, $liveIds, ['verified_at' => now()]);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Step 2: true once for a verification_id whose code was verified for this same recipient and type within VERIFICATION_MINUTES; call it inside the action's DB transaction, so a failed action does not burn the id.
     * @throws Exception 422 unknown type or empty recipient
     */
    public function useVerificationId(string $recipient, string $otpType, string $verificationId): bool
    {
        $recipient = $this->normalise($recipient);
        $this->assertType($otpType);

        // One UPDATE is the check and the use: a second or simultaneous call finds verification_used_at set and gets false.
        return Str::isUuid($verificationId) && Otp::query()
            ->where('verification_signature', $this->verificationSignature($recipient, $otpType, $verificationId))
            ->whereNull('verification_used_at')->where('verified_at', '>', now()->subMinutes(self::VERIFICATION_MINUTES))
            ->update(['verification_used_at' => now()]) === 1;
    }

    /** Void every live code of this recipient and type (e.g. after the action they were for is done); returns how many. */
    public function clear(string $recipient, string $otpType): int
    {
        return $this->liveOtps($this->normalise($recipient), $otpType)->update(['used_at' => now()]);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose otp:cleanup: delete codes older than APP_SETTINGS.retention.otps_days (default 10), one DELETE per 1000 rows on the created_at index.
     * @return int rows deleted
     */
    public function deleteOldOtps(): int
    {
        // Retention is at least a day and no code lives longer (MAX_EXPIRY_MINUTES), so every row this old is already dead: created_at alone decides.
        $days = max((int) ceil(self::MAX_EXPIRY_MINUTES / 1440), (int) $this->systemConfig->setting('APP_SETTINGS', 'retention.otps_days', self::CLEANUP_DAYS));

        return $this->deleteInBatches(Otp::query()->where('created_at', '<', now()->subDays($days)));
    }

    /**
     * @author  Rajeev Prakash
     * @purpose One query for the live codes of this recipient and type (a handful at most), then all in memory: attempt cap, constant-time match, wrong-code count.
     * @return array{0: ?int, 1: list<int>} matching otp_id (null = wrong), every live otp_id newest first
     * @throws Exception 422 unknown type, 429 too many wrong codes (all live codes voided)
     */
    private function matchLiveOtp(string $recipient, string $otpType, string $otp, ?string $signature = null): array
    {
        $this->assertType($otpType);
        $live = $this->liveOtps($recipient, $otpType)->orderByDesc('otp_id')->get(['otp_id', 'code_hash', 'verification_signature', 'attempts']);
        $liveIds = $live->pluck('otp_id')->all();

        if ($live->sum('attempts') >= self::MAX_ATTEMPTS) {
            $this->voidOtps($liveIds);
            throw new Exception('Too many wrong codes. Please ask for a new one.', 429);
        }

        // Any allowed length: the hash matches only the exact code, so a 6-digit guess never fits an 8-digit code.
        $otp = (string) preg_replace('/\D/', '', $otp);
        $codeHash = preg_match('/^\d{' . self::MIN_LENGTH . ',' . self::MAX_LENGTH . '}$/', $otp) === 1 ? $this->hash($recipient, $otpType, $otp) : null;
        $match = $codeHash === null ? null : $live->first(static fn (Otp $row): bool => hash_equals($row->code_hash, $codeHash)
            && ($signature === null || hash_equals($row->verification_signature, $signature)));

        // A wrong code is counted on the newest live code.
        if ($match === null && $liveIds !== []) {
            Otp::query()->whereKey($liveIds[0])->increment('attempts');
        }

        return [$match?->otp_id, $liveIds];
    }

    /** Use up the matched code (the used_at condition lets two simultaneous submits win only once), then void the other live codes, only when there are any. */
    private function useMatchedOtp(int $otpId, array $liveIds, array $values): bool
    {
        if (Otp::query()->whereKey($otpId)->whereNull('used_at')->update(['used_at' => now(), ...$values]) === 0) {
            return false;
        }

        $this->voidOtps(array_values(array_diff($liveIds, [$otpId])));

        return true;
    }

    private function voidOtps(array $otpIds): void
    {
        if ($otpIds !== []) {
            Otp::query()->whereKey($otpIds)->whereNull('used_at')->update(['used_at' => now()]);
        }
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

    /** The stored form of a verification_id: bound to recipient + type, so a leaked table gives no usable id and an id never crosses purposes. */
    private function verificationSignature(string $recipient, string $otpType, string $verificationId): string
    {
        return $this->hash($recipient, $otpType, "verification:{$verificationId}");
    }

    private function key(string $name, string $recipient, string $otpType): string
    {
        return "otp:{$name}:" . hash('sha256', "{$recipient}|{$otpType}");
    }
}
