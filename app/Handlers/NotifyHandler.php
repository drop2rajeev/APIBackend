<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Exceptions\ApiException;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Every email / SMS / WhatsApp / push: one notifications row (queued → sent / failed), sent on the queue by default; one private method per channel.
 */
#[Singleton]
final class NotifyHandler
{
    public const QUEUE = 'notifications';

    /** Fixed, never read from the credentials file, so a planted file cannot send the signed key elsewhere. */
    private const FCM_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    private const RETENTION_LOCK = 'notifications:clear-expired';

    /**
     * @param  array<string, string>  $replace  placeholder => value, applied to subject and body
     * @param  array<int, string|array{file_path: string, name?: string}>  $attachments
     * @return int notification_id
     *
     * @throws Exception 422 on an invalid address
     */
    public function notifyEmail(
        string $subject,
        string $to,
        string $body,
        string $cc = '',
        string $bcc = '',
        ?string $from = null,
        bool $isHtml = true,
        array $replace = [],
        array $attachments = [],
        string $event = 'general',
        ?string $secret = null,
        ?Model $person = null,
        bool $queue = true,
    ): int {
        [$to, $cc, $bcc] = [$this->emailList($to), $this->emailList($cc), $this->emailList($bcc)];

        foreach ([...$to, ...$cc, ...$bcc] as $email) {
            if (! isValidEmail($email)) {
                throw new ApiException('Invalid email: '.$email, 422);
            }
        }

        if ($to === []) {
            throw new ApiException('An email needs at least one recipient.', 422);
        }

        return $this->dispatchMessage([
            'channel' => 'email',
            'recipient' => implode(',', $to),
            'title' => strtr($subject, $replace),
            'body' => strtr($body, $replace),
            'cc' => $cc,
            'bcc' => $bcc,
            'from' => $from,
            'is_html' => $isHtml,
            'attachments' => $attachments,
        ], $event, $secret, $person, $queue);
    }

    /**
     * @param  array<string, string>  $replace  placeholder => value
     * @return int notification_id
     *
     * @throws Exception 422 on an invalid phone number
     */
    public function notifySms(
        string $to,
        string $message,
        array $replace = [],
        string $event = 'general',
        ?string $secret = null,
        ?Model $person = null,
        bool $queue = true,
    ): int {
        $text = [
            'channel' => 'sms',
            'recipient' => $this->phone($to),
            'title' => null,
            'body' => strtr($message, $replace),
        ];

        return $this->dispatchMessage($text, $event, $secret, $person, $queue);
    }

    /**
     * @param  array<string, string>  $replace  placeholder => value
     * @return int notification_id
     *
     * @throws Exception 422 on an invalid phone number
     */
    public function notifyWhatsapp(
        string $to,
        string $message,
        array $replace = [],
        string $event = 'general',
        ?string $secret = null,
        ?Model $person = null,
        bool $queue = true,
    ): int {
        $text = [
            'channel' => 'whatsapp',
            'recipient' => $this->phone($to),
            'title' => null,
            'body' => strtr($message, $replace),
        ];

        return $this->dispatchMessage($text, $event, $secret, $person, $queue);
    }

    /**
     * Push to every live sign-in (Sanctum token with a push token) of the person; the row is also their bell entry.
     *
     * @param  array<string, mixed>  $payload  data for the app: deep link, record ids
     * @param  array<string, string>  $replace  placeholder => value, applied to title and message
     * @return int notification_id
     */
    public function notifyPush(
        Model $person,
        string $title,
        string $message,
        array $payload = [],
        array $replace = [],
        string $event = 'general',
        bool $queue = true,
    ): int {
        return $this->dispatchMessage([
            'channel' => 'push',
            'recipient' => null,
            'title' => strtr($title, $replace),
            'body' => strtr($message, $replace),
            'payload' => $payload,
        ], $event, null, $person, $queue);
    }

    /** Send one logged message now and record the outcome; public because the queued closure calls it. */
    public function deliver(array $message): void
    {
        try {
            $result = match ($message['channel']) {
                'email' => $this->sendEmail($message),
                'sms' => $this->sendSms($message),
                'whatsapp' => $this->sendWhatsapp($message),
                'push' => $this->sendPush($message),
            };
        } catch (Throwable $exception) {
            $this->recordOutcome($message, ['error' => $exception->getMessage()]);

            throw $exception;
        }

        $this->recordOutcome($message, $result);
    }

    /** Rows past the retention window; public because the queued sweep calls it. */
    public function clearExpired(): int
    {
        $keepDays = (int) config('services.notification.retention_days', 60);

        return deleteInBatches(Notification::query()->where('created_at', '<', now()->subDays($keepDays)));
    }

    /** Writes the queued row, then sends on the queue (payload encrypted: it carries the unmasked secret) or right away. */
    private function dispatchMessage(array $message, string $event, ?string $secret, ?Model $person, bool $queue): int
    {
        $mask = static function (?string $text) use ($secret): ?string {
            if ($text === null || $secret === null || $secret === '') {
                return $text;
            }

            return str_replace($secret, str_repeat('•', mb_strlen($secret)), $text);
        };

        // Only users and admins sign in, so any other person model is an admin.
        $personColumn = match (true) {
            $person === null => null,
            $person instanceof User => 'user_id',
            default => 'admin_id',
        };

        $message['notification_id'] = Notification::query()->create([
            'user_id' => $personColumn === 'user_id' ? $person->getKey() : null,
            'admin_id' => $personColumn === 'admin_id' ? $person->getKey() : null,
            'channel' => $message['channel'],
            'event_name' => Str::limit($event, 50, ''),
            'recipient' => $message['recipient'] === null ? null : Str::limit($message['recipient'], 191, ''),
            'title' => $message['title'] === null ? null : Str::limit((string) $mask($message['title']), 150, ''),
            'body' => (string) $mask($message['body']),
            'payload' => ($message['payload'] ?? []) === [] ? null : $message['payload'],
        ])->notification_id;

        $message['secret'] = $secret;
        $message['person'] = $person === null ? null : [$person->getMorphClass(), $person->getKey()];

        $this->clearExpiredDaily();

        if ($queue) {
            $sealed = Crypt::encrypt($message);
            // afterCommit: inside a transaction (register) the job must not run before its row and person exist.
            dispatch(static fn () => app(self::class)->deliver(Crypt::decrypt($sealed)))->onQueue(self::QUEUE)->afterCommit();
        } else {
            $this->deliver($message);
        }

        return $message['notification_id'];
    }

    /** One UPDATE per attempt: sent, or failed with the (masked) reason. */
    private function recordOutcome(array $message, array $result): void
    {
        $error = $result['error'] ?? null;
        $secret = $message['secret'] ?? null;

        if ($error !== null && $secret !== null && $secret !== '') {
            $error = str_replace($secret, str_repeat('•', mb_strlen($secret)), $error);
        }

        Notification::query()->whereKey($message['notification_id'])->update([
            'status' => $error === null ? 'sent' : 'failed',
            'provider' => $result['provider'] ?? null,
            'provider_message_id' => $result['provider_message_id'] ?? null,
            // A builder update skips the model's casts, so the JSON column is encoded here.
            'delivery_details' => isset($result['details']) ? json_encode($result['details']) : null,
            'error_message' => $error === null ? null : Str::limit($error, 250),
            'sent_at' => $error === null ? now() : null,
            'attempt_count' => DB::raw('attempt_count + 1'),
        ]);
    }

    private function sendEmail(array $message): array
    {
        $to = explode(',', (string) $message['recipient']);
        $cc = $message['cc'];
        $bcc = $message['bcc'];

        // Outside production mail never reaches a real person.
        if (! app()->isProduction()) {
            $to = $this->emailList((string) config('services.notification.mail_test_to'));
            $cc = $bcc = [];

            if ($to === []) {
                return ['error' => 'MAIL_TEST_TO is empty outside production; not sent.'];
            }
        }

        Mail::send([], [], static function (Message $mail) use ($message, $to, $cc, $bcc): void {
            $mail->to($to)->subject((string) $message['title']);

            if (($message['from'] ?? null) !== null) {
                preg_match('/^(.*?)\s*<(.+)>$/', $message['from'], $parts) === 1
                    ? $mail->from(trim($parts[2]), trim($parts[1]))
                    : $mail->from($message['from']);
            }

            $cc === [] || $mail->cc($cc);
            $bcc === [] || $mail->bcc($bcc);
            $message['is_html'] ? $mail->html($message['body']) : $mail->text($message['body']);

            foreach ($message['attachments'] as $attachment) {
                is_array($attachment)
                    ? $mail->attach($attachment['file_path'], ['as' => $attachment['name'] ?? basename($attachment['file_path'])])
                    : $mail->attach($attachment);
            }
        });

        return ['provider' => (string) config('mail.default')];
    }

    private function sendSms(array $message): array
    {
        $provider = (string) config('services.notification.sms.provider', 'log');

        return match ($provider) {
            'log' => $this->logMessage('SMS to '.$message['recipient'], $message),
            'twilio' => $this->sendThroughTwilio($message, (string) config('services.notification.sms.twilio.from'), (string) $message['recipient']),
            default => throw new Exception("Unknown SMS provider [{$provider}]."),
        };
    }

    private function sendWhatsapp(array $message): array
    {
        $provider = (string) config('services.notification.whatsapp.provider', 'log');

        return match ($provider) {
            'log' => $this->logMessage('WhatsApp to '.$message['recipient'], $message),
            'twilio' => $this->sendThroughTwilio(
                $message,
                'whatsapp:'.config('services.notification.whatsapp.twilio.from'),
                'whatsapp:'.$message['recipient'],
            ),
            default => throw new Exception("Unknown WhatsApp provider [{$provider}]."),
        };
    }

    /** SMS and WhatsApp share Twilio's Messages API; WhatsApp numbers carry the "whatsapp:" prefix. */
    private function sendThroughTwilio(array $message, string $from, string $to): array
    {
        $config = config('services.notification.sms.twilio');

        $url = "https://api.twilio.com/2010-04-01/Accounts/{$config['sid']}/Messages.json";

        $response = Http::asForm()
            ->withBasicAuth((string) $config['sid'], (string) $config['token'])
            ->timeout(10)
            ->post($url, ['From' => $from, 'To' => $to, 'Body' => $message['body']])
            ->throw();

        return [
            'provider' => 'twilio',
            'provider_message_id' => $response->json('sid'),
            'details' => ['status' => $response->json('status')],
        ];
    }

    private function sendPush(array $message): array
    {
        [$personType, $personId] = $message['person'];

        // One query: the person's live sign-ins that registered a push token.
        $deviceTokens = PersonalAccessToken::query()
            ->where('tokenable_type', $personType)->where('tokenable_id', $personId)
            ->whereNotNull('push_token')
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->distinct()->pluck('push_token')->all();

        if ($deviceTokens === []) {
            return ['error' => 'No signed-in device with a push token.'];
        }

        $provider = (string) config('services.notification.push.provider', 'log');

        return match ($provider) {
            'log' => $this->logMessage('Push to '.count($deviceTokens).' device(s)', $message),
            'fcm' => $this->sendPushThroughFcm($message, $deviceTokens),
            default => throw new Exception("Unknown push provider [{$provider}]."),
        };
    }

    /** FCM HTTP v1, every device in parallel; a token FCM no longer knows is cleared from its sign-in. */
    private function sendPushThroughFcm(array $message, array $deviceTokens): array
    {
        $credentials = json_decode((string) @file_get_contents((string) config('services.notification.push.fcm_credentials')), true);

        $isComplete = is_array($credentials)
            && ! empty($credentials['project_id'])
            && ! empty($credentials['client_email'])
            && ! empty($credentials['private_key']);

        if (! $isComplete) {
            throw new Exception('FCM credentials file is missing or invalid (FCM_CREDENTIALS).');
        }

        $accessToken = $this->fcmAccessToken($credentials);
        $url = "https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send";
        // FCM data values must be strings.
        $data = array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : (string) json_encode($value),
            $message['payload'] ?? [],
        );

        $bodyFor = static fn (string $deviceToken): array => ['message' => array_filter([
            'token' => $deviceToken,
            'notification' => ['title' => (string) $message['title'], 'body' => $message['body']],
            'data' => $data === [] ? null : $data,
        ])];

        $responses = Http::pool(static fn (Pool $pool): array => array_map(
            static fn (string $deviceToken) => $pool->as($deviceToken)
                ->withToken($accessToken)
                ->timeout(5)
                ->post($url, $bodyFor($deviceToken)),
            $deviceTokens,
        ));

        $details = [];
        $deadTokens = [];

        foreach ($responses as $deviceToken => $response) {
            $ok = $response instanceof Response && $response->successful();
            $error = match (true) {
                $ok => null,
                $response instanceof Response => $response->json('error.status'),
                default => 'connection failed',
            };
            $details[] = ['device' => '…'.substr((string) $deviceToken, -6), 'ok' => $ok, 'error' => $error];

            if ($response instanceof Response && ($response->status() === 404 || $response->json('error.details.0.errorCode') === 'UNREGISTERED')) {
                $deadTokens[] = $deviceToken;
            }
        }

        if ($deadTokens !== []) {
            PersonalAccessToken::query()->whereIn('push_token', $deadTokens)->update(['push_token' => null]);
        }

        $sentCount = count(array_filter(array_column($details, 'ok')));

        return $sentCount === 0
            ? ['provider' => 'fcm', 'details' => $details, 'error' => 'Push failed on every device.']
            : ['provider' => 'fcm', 'details' => $details];
    }

    /** Google OAuth token signed with the service-account key (RS256 JWT, no SDK); cached 50 of its 60 minutes. */
    private function fcmAccessToken(array $credentials): string
    {
        return Cache::remember('fcm:access-token:'.$credentials['project_id'], 3000, static function () use ($credentials): string {
            $base64Url = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
            $now = time();
            $unsigned = $base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$base64Url((string) json_encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => self::FCM_TOKEN_URI,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new Exception('Could not sign the FCM token request.');
            }

            return (string) Http::asForm()->timeout(5)->post(self::FCM_TOKEN_URI, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$base64Url($signature),
            ])->throw()->json('access_token');
        });
    }

    /** The "log" provider: development, or a channel not set up yet. */
    private function logMessage(string $summary, array $message): array
    {
        Log::info('[notification] '.$summary, ['notification_id' => $message['notification_id'], 'title' => $message['title']]);

        return ['provider' => 'log'];
    }

    /** At most one queued sweep a day, from the write path, so no scheduler is needed. */
    private function clearExpiredDaily(): void
    {
        if (Cache::add(self::RETENTION_LOCK, true, now()->addDay())) {
            dispatch(static fn (): int => app(self::class)->clearExpired())->onQueue(self::QUEUE);
        }
    }

    /** @throws Exception 422 */
    private function phone(string $number): string
    {
        $number = (string) preg_replace('/[\s\-()]/', '', $number);

        if (preg_match('/^\+?\d{8,15}$/', $number) !== 1) {
            throw new ApiException('Invalid phone number: '.$number, 422);
        }

        return $number;
    }

    /** Comma-separated addresses, trimmed, lowercase, without blanks or repeats. */
    private function emailList(string $addresses): array
    {
        $emails = array_map(static fn (string $email): string => Str::lower(trim($email)), explode(',', $addresses));

        return array_values(array_unique(array_filter($emails)));
    }
}
