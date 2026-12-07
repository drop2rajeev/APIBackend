<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Admin;
use App\Models\Notification;
use App\Traits\UsesHandlers;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use RuntimeException;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Every email, SMS and push: notifyEmail / notifySms / notifyPush build the options, notify() sends now and records one notifications row, notifyAsync() queues it.
 */
#[Singleton]
final class NotificationHandler
{
    use UsesHandlers;

    /** Google's token endpoint is fixed: the token_uri inside an uploaded credentials file is never followed (SSRF). */
    private const string FCM_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public const array CHANNELS = ['email', 'sms', 'push'];

    /**
     * @author  Rajeev Prakash
     * @purpose Send an email. $to / $cc / $bcc are comma lists; $from is "Name <address>" or an address (default MAIL_FROM_*); $replace swaps placeholders in every text field;
     *          $attachments are paths or ['file_path' => ..., 'name' => ...]; $secret (e.g. an OTP) is masked in the log. Async by default: mail never runs inside a request (2-second rule).
     * @throws Exception 422 invalid address / attachment, provider error (sync only; async failures land in Queue jobs → Failed)
     */
    public function notifyEmail(
        string $subject,
        string $to,
        string $body = '',
        string $cc = '',
        string $bcc = '',
        string $from = '',
        string $emailType = 'text/html',
        array $replace = [],
        array $attachments = [],
        bool $async = true,
        string $event = 'general',
        ?string $secret = null,
    ): bool {
        $options = [
            'subject' => $subject,
            'from' => $from,
            'cc' => $cc,
            'bcc' => $bcc,
            'replace' => $replace,
            'attachments' => $attachments,
            'is_html' => $emailType === 'text/html',
            'event' => $event,
            'secret' => $secret,
        ];

        return $async ? $this->notifyAsync('email', $to, $body, $options) : $this->notify('email', $to, $body, $options);
    }

    /** SMS through the APP_SETTINGS.sms provider; $secret (e.g. an OTP) is masked in the log. */
    public function notifySms(string $to, string $message, array $replace = [], bool $async = true, string $event = 'general', ?string $secret = null): bool
    {
        $options = ['replace' => $replace, 'event' => $event, 'secret' => $secret];

        return $async ? $this->notifyAsync('sms', $to, $message, $options) : $this->notify('sms', $to, $message, $options);
    }

    /** Push to these admins' devices (FCM) and their panel bell; $adminIds is an id, a list or a comma list; $data travels with the push, $link opens on click. */
    public function notifyPush(string $title, string $body, int|string|array $adminIds, array $data = [], string $link = '', array $replace = [], bool $async = true, string $event = 'general'): bool
    {
        $to = implode(',', array_map(intval(...), is_array($adminIds) ? $adminIds : explode(',', (string) $adminIds)));
        $options = ['subject' => $title, 'data' => $data, 'link' => $link, 'replace' => $replace, 'event' => $event];

        return $async ? $this->notifyAsync('push', $to, $body, $options) : $this->notify('push', $to, $body, $options);
    }

    /** notifyPush to every active, verified admin. */
    public function notifyAdmins(string $event, string $title, string $body, array $payload = []): bool
    {
        $adminIds = Admin::query()->where('is_active', true)->whereNotNull('email_verified_at')->pluck('admin_id')->all();

        return $adminIds === [] || $this->notifyPush($title, $body, $adminIds, $payload, event: $event);
    }

    /**
     * @author  Rajeev Prakash
     * @purpose Send now on $channel and record the outcome (one notifications row per message, per admin for push) exactly once; public because the queued closure calls it.
     * @throws Exception unknown channel, 422 invalid input, or the provider error (the failed row is recorded first)
     */
    public function notify(string $channel, string $to, string $message = '', array $options = []): bool
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new Exception("Notification channel [{$channel}] not found.", 422);
        }

        [$to, $message, $options] = $this->fillPlaceholders($to, $message, $options);

        return match ($channel) {
            'email' => $this->sendEmail($to, $message, $options),
            'sms' => $this->sendSms($to, $message, $options),
            'push' => $this->sendPush($to, $message, $options),
        };
    }

    /** Log a queued row now (one per admin for push), then queue notify() after the DB commit; the worker turns the same row into sent / failed. The payload is encrypted, so an OTP or personal data never sits readable in jobs / failed_jobs. */
    private function notifyAsync(string $channel, string $to, string $message = '', array $options = []): bool
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new Exception("Notification channel [{$channel}] not found.", 422);
        }

        [$to, $message, $options] = $this->fillPlaceholders($to, $message, $options);
        $title = $channel === 'sms' ? null : (string) ($options['subject'] ?? '');
        $options['notification_ids'] = match ($channel) {
            'push' => array_map(fn (int $adminId) => $this->record('push', null, $title, $message, $options, 'queued', null, [], 'fcm', $options['data'] ?? [], $adminId), $this->adminIds($to)),
            'email' => [$this->record('email', trim(explode(',', $to)[0]), $title, $message, $options, 'queued', null, ['to' => $to, 'cc' => $options['cc'] ?? '', 'bcc' => $options['bcc'] ?? ''], config('mail.default'))],
            'sms' => [$this->record('sms', $to, null, $message, $options, 'queued', null, [], $this->systemConfig->setting('APP_SETTINGS', 'sms.provider'))],
        };
        $payload = Crypt::encryptString(json_encode([$channel, $to, $message, $options]));

        // static: a bound $this would drag this handler into the queue payload.
        dispatch(static function () use ($payload): void {
            [$channel, $to, $message, $options] = json_decode(Crypt::decryptString($payload), true);
            app(self::class)->notify($channel, $to, $message, $options);
        })->afterCommit()->onQueue('notifications');

        return true;
    }

    /** Placeholders are filled before sending and logging, so the row shows exactly what went out. */
    private function fillPlaceholders(string $to, string $message, array $options): array
    {
        foreach ($options['replace'] ?? [] as $search => $value) {
            [$to, $message] = [Str::replace((string) $search, (string) $value, $to), Str::replace((string) $search, (string) $value, $message)];
            foreach (['subject', 'from', 'cc', 'bcc'] as $field) {
                $options[$field] = Str::replace((string) $search, (string) $value, (string) ($options[$field] ?? ''));
            }
        }
        $options['replace'] = [];

        return [$to, $message, $options];
    }

    /** @return list<int> */
    private function adminIds(string $to): array
    {
        return array_values(array_filter(array_map(intval(...), explode(',', $to))));
    }

    /** @throws Exception 422 invalid address / attachment, or the mailer error */
    private function sendEmail(string $to, string $body, array $options): bool
    {
        $list = static fn (string|array $value): array => array_values(array_unique(array_filter(array_map(
            static fn ($email) => mb_strtolower(trim((string) $email)),
            is_array($value) ? $value : explode(',', $value),
        ))));
        [$toList, $ccList, $bccList] = [$list($to), $list($options['cc'] ?? ''), $list($options['bcc'] ?? '')];
        $subject = (string) ($options['subject'] ?? '');
        $from = (string) ($options['from'] ?? '') ?: config('mail.from.name') . ' <' . config('mail.from.address') . '>';
        $details = [];

        $row = fn (string $status, ?string $error, array $details) => $this->record('email', $toList[0] ?? $to, $subject, $body, $options, $status, $error, $details, config('mail.default'), [
            'to' => $toList, 'cc' => $ccList, 'bcc' => $bccList, 'from' => $from,
            'attachments' => array_map(static fn ($a) => is_array($a) ? ($a['name'] ?? basename((string) ($a['file_path'] ?? ''))) : basename((string) $a), $options['attachments'] ?? []),
        ]);

        try {
            foreach ([...$toList, ...$ccList, ...$bccList] as $email) {
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new Exception("Invalid email address: {$email}", 422);
                }
            }

            if ($toList === []) {
                throw new Exception('An email needs at least one recipient.', 422);
            }

            // Outside production mail goes only to MAIL_TEST_TO (or the signed-in admin), never to real customers; the row keeps the intended recipients.
            if (! app()->isProduction() && filled(config('mail.test_to'))) {
                $admin = Auth::guard('admin')->user();
                $toList = $admin ? [$admin->email] : $list((string) config('mail.test_to'));
                [$ccList, $bccList] = [[], []];
                $details['redirected_to'] = $toList;
            }

            Mail::send([], [], function ($mail) use ($toList, $ccList, $bccList, $subject, $body, $from, $options): void {
                $mail->to($toList)->subject($subject);
                preg_match('/^\s*(.*?)\s*<(.+)>\s*$/', $from, $parts) === 1 ? $mail->from(trim($parts[2]), trim($parts[1], ' "')) : $mail->from($from);
                $ccList === [] || $mail->cc($ccList);
                $bccList === [] || $mail->bcc($bccList);
                ($options['is_html'] ?? true) ? $mail->html($body) : $mail->text($body);

                foreach ($options['attachments'] ?? [] as $attachment) {
                    match (true) {
                        is_string($attachment) => $mail->attach($attachment),
                        is_array($attachment) && isset($attachment['file_path']) => $mail->attach($attachment['file_path'], ['as' => $attachment['name'] ?? basename((string) $attachment['file_path'])]),
                        default => throw new Exception('Invalid attachment: give a path or [file_path, name].', 422),
                    };
                }
            });
        } catch (Throwable $e) {
            $row('failed', $e->getMessage(), $details);

            throw new Exception($e->getMessage(), (int) $e->getCode() ?: 500, $e);
        }

        $row('sent', null, $details);

        return true;
    }

    /** @throws Exception 503 SMS off / not configured, 502 provider refused */
    private function sendSms(string $to, string $message, array $options): bool
    {
        $provider = $this->systemConfig->setting('APP_SETTINGS', 'sms.provider');

        try {
            $this->smsHandler->send($to, $message);
        } catch (Throwable $e) {
            $this->record('sms', $to, null, $message, $options, 'failed', $e->getMessage(), [], $provider);

            throw new Exception($e->getMessage(), (int) $e->getCode() ?: 500, $e);
        }

        $this->record('sms', $to, null, $message, $options, 'sent', null, [], $provider);

        return true;
    }

    /** One row per admin (their bell); false when no device took it. A missing device or FCM setup is recorded, not thrown: the bell still shows the message. */
    private function sendPush(string $to, string $body, array $options): bool
    {
        $title = (string) ($options['subject'] ?? '');
        $anySent = false;
        $adminIds = $this->adminIds($to);
        // One query for every admin's devices (live API sign-ins with a push token, admins-provider apps only: elsewhere user_id is a users.user_id), grouped in memory.
        $devicesByAdmin = Passport::token()->newQuery()->whereIn('user_id', $adminIds)->where('revoked', false)->whereNotNull('push_token')
            ->whereHas('client', fn ($q) => $q->where('provider', 'admins'))
            ->whereHas('refreshToken', fn ($q) => $q->where('revoked', false)->where('expires_at', '>', now()))
            ->get(['id', 'user_id', 'push_token'])->groupBy('user_id');

        foreach ($adminIds as $index => $adminId) {
            $devices = ($devicesByAdmin->get($adminId) ?? collect())->pluck('push_token', 'id')->unique();
            $results = [];
            $error = match (true) {
                $devices->isEmpty() => 'No device registered for push.',
                ! $this->fcmConfigured() => 'FCM is not configured (APP_SETTINGS.fcm + FCM_CREDENTIALS_PATH).',
                default => null,
            };

            if ($error === null) {
                foreach ($devices as $tokenId => $token) {
                    $results['device_' . (count($results) + 1)] = $this->sendToDevice((string) $tokenId, $token, $title, $body, $options);
                }
                $error = in_array('sent', $results, true) ? null : 'Push failed on every device.';
            }

            $this->record('push', null, $title, $body, [...$options, 'row' => $index], $error === null ? 'sent' : 'failed', $error, $results, 'fcm', $options['data'] ?? [], $adminId);
            $anySent = $anySent || $error === null;
        }

        return $anySent;
    }

    /** The single writer of notifications rows: creates the row, or updates the queued one ($options['notification_ids'][row]) on a later send / retry; the secret is masked everywhere. */
    private function record(string $channel, ?string $recipient, ?string $title, string $body, array $options, string $status, ?string $error, array $details, ?string $provider, array $payload = [], ?int $adminId = null): int
    {
        $secret = (string) ($options['secret'] ?? '');
        $mask = static fn (?string $text): ?string => $secret === '' || $text === null ? $text : str_replace($secret, str_repeat('•', mb_strlen($secret)), $text);
        $values = [
            'admin_id' => $adminId,
            'channel' => $channel,
            'event_name' => Str::limit((string) ($options['event'] ?? 'general'), 50, ''),
            'recipient' => $recipient === null ? null : Str::limit(mb_strtolower($recipient), 191, ''),
            'title' => $title === null ? null : Str::limit((string) $mask($title), 150, ''),
            'body' => (string) $mask($body),
            'payload' => $payload === [] ? null : $payload,
            'status' => $status,
            'provider' => $provider,
            'delivery_details' => $details === [] ? null : $details,
            'error_message' => $error === null ? null : Str::limit((string) $mask($error), 250),
            'sent_at' => $status === 'sent' ? now() : null,
        ];
        $queuedId = $options['notification_ids'][$options['row'] ?? 0] ?? null;
        // The queued row is updated in one statement (JSON columns encoded by hand, as a builder update skips casts); created only when there is none.
        $updated = $queuedId !== null && Notification::query()->whereKey($queuedId)->update([
            ...$values,
            'payload' => $values['payload'] === null ? null : json_encode($values['payload']),
            'delivery_details' => $values['delivery_details'] === null ? null : json_encode($values['delivery_details']),
            'attempt_count' => DB::raw('attempt_count + 1'),
        ]) === 1;

        return $updated ? (int) $queuedId : Notification::query()->create([...$values, 'attempt_count' => $status === 'queued' ? 0 : 1])->notification_id;
    }

    private function sendToDevice(string $tokenId, string $token, string $title, string $body, array $options): string
    {
        try {
            $response = Http::timeout(10)->connectTimeout(3)->withoutRedirecting()->withToken($this->fcmAccessToken())
                ->post('https://fcm.googleapis.com/v1/projects/' . $this->fcmCredentials()['project_id'] . '/messages:send', [
                    'message' => [
                        'token' => $token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'data' => array_map('strval', [...($options['data'] ?? []), 'event' => (string) ($options['event'] ?? 'general')]),
                        'webpush' => ['fcm_options' => ['link' => ($options['link'] ?? '') ?: route('admin.dashboard')]],
                    ],
                ]);
        } catch (Throwable $e) {
            return 'error: ' . $e->getMessage();
        }

        if ($response->successful()) {
            return 'sent';
        }

        // FCM says the token is gone (app removed, permission revoked): drop it so it is never tried again.
        if ($response->status() === 404 || $response->json('error.details.0.errorCode') === 'UNREGISTERED') {
            Passport::token()->newQuery()->whereKey($tokenId)->update(['push_token' => null]);

            return 'removed: token no longer valid';
        }

        return 'error: HTTP ' . $response->status();
    }

    private function fcmConfigured(): bool
    {
        $path = (string) config('services.fcm.credentials_path');

        return (bool) $this->systemConfig->setting('APP_SETTINGS', 'fcm.enabled', false) && $path !== '' && is_readable($path);
    }

    /** @return array{project_id: string, client_email: string, private_key: string, token_uri: string} */
    private function fcmCredentials(): array
    {
        return json_decode((string) file_get_contents((string) config('services.fcm.credentials_path')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** OAuth2 access token from the service account (signed JWT), cached until shortly before it expires. */
    private function fcmAccessToken(): string
    {
        return Cache::remember('fcm:access-token', now()->addMinutes(50), function (): string {
            $credentials = $this->fcmCredentials();
            $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
            $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => self::FCM_TOKEN_URI,
                'iat' => time(),
                'exp' => time() + 3600,
            ]);

            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the FCM service-account token.');
            }

            return (string) Http::asForm()->timeout(10)->withoutRedirecting()->post(self::FCM_TOKEN_URI, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '='),
            ])->throw()->json('access_token');
        });
    }
}
