<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Admin;
use App\Models\AdminDevice;
use App\Models\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Every notification goes through here: it is logged in notifications first, then delivered on a queue worker (push via FCM HTTP v1).
 */
final class NotificationService
{
    /** One push row per active, verified admin; delivery runs after the DB commit on the notifications queue, never inside the request. */
    public function notifyAdmins(string $event, string $title, string $body, array $payload = []): void
    {
        $ids = Admin::query()->where('is_active', true)->whereNotNull('email_verified_at')->pluck('admin_id')
            ->map(fn (int $adminId): int => Notification::query()->create([
                'admin_id' => $adminId,
                'channel' => 'push',
                'event_name' => $event,
                'title' => $title,
                'body' => $body,
                'payload' => $payload,
                'status' => 'queued',
            ])->notification_id)
            ->all();

        if ($ids !== []) {
            dispatch(static fn () => app(self::class)->deliverAdminPush($ids))->afterCommit()->onQueue('notifications');
        }
    }

    /** Sends each row to its admin's devices and records the outcome on the row; invalid tokens are removed. */
    public function deliverAdminPush(array $notificationIds): void
    {
        foreach (Notification::query()->whereIn('notification_id', $notificationIds)->get() as $notification) {
            $devices = AdminDevice::query()->where('admin_id', $notification->admin_id)->get();
            $results = [];
            $error = match (true) {
                $devices->isEmpty() => 'No device registered for push.',
                ! $this->fcmConfigured() => 'FCM is not configured (services.fcm).',
                default => null,
            };

            if ($error === null) {
                foreach ($devices as $device) {
                    $results[$device->admin_device_id] = $this->sendToDevice($device, $notification);
                }
                $error = in_array('sent', $results, true) ? null : 'Push failed on every device.';
            }

            $notification->forceFill([
                'status' => $error === null ? 'sent' : 'failed',
                'provider' => 'fcm',
                'delivery_details' => $results === [] ? null : $results,
                'error_message' => $error,
                'attempt_count' => $notification->attempt_count + 1,
                'sent_at' => $error === null ? now() : null,
            ])->save();
        }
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

        return (bool) config('services.fcm.enabled') && $path !== '' && is_readable($path);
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
