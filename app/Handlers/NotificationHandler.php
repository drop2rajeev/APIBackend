<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Admin;
use App\Models\AdminDevice;
use App\Models\Notification;
use App\Traits\UsesHandlers;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Every notification goes through here ($this->notificationHandler->sendMail / sendSms / sendPush): logged in notifications first, delivered on the notifications queue.
 */
#[Singleton]
final class NotificationHandler
{
    use UsesHandlers;

    public function sendMail(string $to, string $subject, string $body, string $event = 'general'): void
    {
        $this->queue([['channel' => 'email', 'recipient' => Str::lower($to), 'event_name' => $event, 'title' => $subject, 'body' => $body]]);
    }

    public function sendSms(string $phone, string $body, string $event = 'general'): void
    {
        $this->queue([['channel' => 'sms', 'recipient' => $phone, 'event_name' => $event, 'body' => $body]]);
    }

    /** Push to these admins' devices (FCM) and their panel bell; users join when the app login stores device tokens. */
    public function sendPush(int|array $adminIds, string $title, string $body, array $payload = [], string $event = 'general'): void
    {
        $this->queue(array_map(static fn (int $adminId): array => [
            'admin_id' => $adminId, 'channel' => 'push', 'event_name' => $event, 'title' => $title, 'body' => $body, 'payload' => $payload,
        ], (array) $adminIds));
    }

    /** sendPush to every active, verified admin. */
    public function notifyAdmins(string $event, string $title, string $body, array $payload = []): void
    {
        $adminIds = Admin::query()->where('is_active', true)->whereNotNull('email_verified_at')->pluck('admin_id')->all();

        $this->sendPush($adminIds, $title, $body, $payload, $event);
    }

    /** Worker side: sends each row on its channel and records the outcome on the row. */
    public function deliver(array $notificationIds): void
    {
        foreach (Notification::query()->whereIn('notification_id', $notificationIds)->where('status', 'queued')->get() as $notification) {
            [$provider, $results, $error] = match ($notification->channel) {
                'push' => $this->deliverPush($notification),
                'email' => $this->deliverMail($notification),
                'sms' => $this->deliverSms($notification),
                default => [null, [], "The {$notification->channel} channel is not built yet."],
            };

            $notification->forceFill([
                'status' => $error === null ? 'sent' : 'failed',
                'provider' => $provider,
                'delivery_details' => $results === [] ? null : $results,
                'error_message' => $error === null ? null : Str::limit($error, 250),
                'attempt_count' => $notification->attempt_count + 1,
                'sent_at' => $error === null ? now() : null,
            ])->save();
        }
    }

    /** Logged as queued first, then delivered after the DB commit, never inside the request (2-second rule). */
    private function queue(array $rows): void
    {
        $ids = array_map(static fn (array $row): int => Notification::query()->create([...$row, 'status' => 'queued'])->notification_id, $rows);

        if ($ids !== []) {
            dispatch(static fn () => app(self::class)->deliver($ids))->afterCommit()->onQueue('notifications');
        }
    }

    /** @return array{0: ?string, 1: array, 2: ?string} provider, per-device results, error */
    private function deliverPush(Notification $notification): array
    {
        $devices = AdminDevice::query()->where('admin_id', $notification->admin_id)->get();
        $results = [];
        $error = match (true) {
            $devices->isEmpty() => 'No device registered for push.',
            ! $this->fcmConfigured() => 'FCM is not configured (APP_SETTINGS.fcm + FCM_CREDENTIALS_PATH).',
            default => null,
        };

        if ($error === null) {
            foreach ($devices as $device) {
                $results[$device->admin_device_id] = $this->sendToDevice($device, $notification);
            }
            $error = in_array('sent', $results, true) ? null : 'Push failed on every device.';
        }

        return ['fcm', $results, $error];
    }

    /** @return array{0: ?string, 1: array, 2: ?string} */
    private function deliverMail(Notification $notification): array
    {
        try {
            Mail::raw($notification->body, static fn ($mail) => $mail->to($notification->recipient)->subject((string) $notification->title));
        } catch (Throwable $e) {
            return [config('mail.default'), [], $e->getMessage()];
        }

        return [config('mail.default'), [], null];
    }

    /** @return array{0: ?string, 1: array, 2: ?string} */
    private function deliverSms(Notification $notification): array
    {
        try {
            $this->smsHandler->send((string) $notification->recipient, $notification->body);
        } catch (Throwable $e) {
            return [$this->systemConfig->setting('APP_SETTINGS', 'sms.provider'), [], $e->getMessage()];
        }

        return [$this->systemConfig->setting('APP_SETTINGS', 'sms.provider'), [], null];
    }

    private function sendToDevice(AdminDevice $device, Notification $notification): string
    {
        try {
            $response = Http::timeout(10)->connectTimeout(3)->withToken($this->fcmAccessToken())
                ->post('https://fcm.googleapis.com/v1/projects/' . $this->fcmCredentials()['project_id'] . '/messages:send', [
                    'message' => [
                        'token' => $device->device_token,
                        'notification' => ['title' => $notification->title, 'body' => $notification->body],
                        'data' => array_map('strval', [...($notification->payload ?? []), 'event' => $notification->event_name]),
                        'webpush' => ['fcm_options' => ['link' => route('admin.dashboard')]],
                    ],
                ]);
        } catch (Throwable $e) {
            return 'error: ' . $e->getMessage();
        }

        if ($response->successful()) {
            $device->forceFill(['last_used_at' => now()])->save();

            return 'sent';
        }

        // FCM says the token is gone (app removed, permission revoked): drop it so it is never tried again.
        if ($response->status() === 404 || $response->json('error.details.0.errorCode') === 'UNREGISTERED') {
            $device->delete();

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
                'aud' => $credentials['token_uri'],
                'iat' => time(),
                'exp' => time() + 3600,
            ]);

            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the FCM service-account token.');
            }

            return (string) Http::asForm()->timeout(10)->post($credentials['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '='),
            ])->throw()->json('access_token');
        });
    }
}
