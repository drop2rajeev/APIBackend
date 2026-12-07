<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\SystemConfig;
use Illuminate\Database\Seeder;

/**
 * @author  Rajeev Prakash
 * @purpose Register the two application settings rows: APP_SETTINGS (how the platform runs) and LOGIN (how people sign in); values changed in the admin panel are kept on re-seed.
 */
class SystemConfigSeeder extends Seeder
{
    /** Keys of earlier versions, merged into APP_SETTINGS / LOGIN; removed so the panel shows only the live ones. */
    private const array MERGED_KEYS = ['ERROR_ALERT', 'MAINTENANCE', 'RETENTION', 'FCM', 'SMS', 'SOCIAL_LOGIN', 'OTP'];

    public function run(): void
    {
        $this->seed('APP_SETTINGS', 'How the platform runs: maintenance, error alerts, log retention (days), push (FCM web config), SMS and brand (product / company name for every copyright line). Secrets are in .env (config/services.php).', [
            'maintenance' => [
                'enabled' => false,
                'message' => 'We are down for maintenance. Please try again shortly.',
                'retry_after' => 0,
                'ends_at' => null,
                'allow_app_ids' => [],
            ],
            // First seed from env (config/services.php), which is also the fallback when the DB is down.
            'error_alert' => array_intersect_key((array) config('services.error_alert'), array_flip(['enabled', 'environments', 'platforms', 'queue', 'dedupe_minutes', 'max_per_minute'])),
            'retention' => ['cron_logs_days' => 90, 'failed_jobs_days' => 30, 'notifications_days' => 180, 'audit_days' => 365, 'otps_days' => 10],
            'fcm' => [
                'enabled' => false,
                'web' => ['apiKey' => '', 'projectId' => '', 'messagingSenderId' => '', 'appId' => '', 'vapidKey' => ''],
            ],
            'sms' => ['enabled' => false, 'provider' => 'log', 'sender' => ''],
            // The SaaS company behind the product: every copyright line comes from here, never from a client.
            'brand' => ['product_name' => (string) config('app.name'), 'company_name' => (string) config('app.name'), 'website' => '', 'support_email' => ''],
        ]);

        $this->seed('LOGIN', 'How people sign in: Google / GitHub (on/off, public client id, redirect URI) and one-time codes per platform (admin = admin panel, user = client / employee apps). Client secrets are in .env.', [
            'google' => ['enabled' => false, 'client_id' => '', 'redirect_uri' => ''],
            'github' => ['enabled' => false, 'client_id' => '', 'redirect_uri' => ''],
            'otp' => [
                'admin' => ['email' => false, 'sms' => false],
                'user' => ['email' => false, 'sms' => false],
            ],
        ]);

        SystemConfig::query()->whereIn('config_key', self::MERGED_KEYS)->delete();
        $this->command?->info('Seeded APP_SETTINGS and LOGIN');
    }

    /** Defaults fill only what is missing: a value already stored (e.g. changed in the admin panel) wins on re-seed. */
    private function seed(string $configKey, string $description, array $defaults): void
    {
        $stored = SystemConfig::getValue($configKey, fresh: true)['config_value'] ?? [];

        SystemConfig::setValue(key: $configKey, value: array_replace_recursive($defaults, $stored), description: $description);
    }
}
