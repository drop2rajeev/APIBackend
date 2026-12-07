<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Traits\UsesHandlers;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * @author  Rajeev Prakash
 * @purpose Send one SMS through the provider chosen in APP_SETTINGS.sms (log for development, Twilio); secrets come from env.
 */
#[Singleton]
final class SmsHandler
{
    use UsesHandlers;

    public const array PROVIDERS = ['log', 'twilio'];

    /** Switched on and the chosen provider has its credentials, so a half-configured SMS is never offered as a channel. */
    public function isReady(): bool
    {
        return match ((bool) $this->systemConfig->setting('APP_SETTINGS', 'sms.enabled', false) ? $this->systemConfig->setting('APP_SETTINGS', 'sms.provider') : null) {
            // The log provider writes codes in plain text to storage/logs, so production never treats it as ready.
            'log' => ! app()->isProduction(),
            'twilio' => filled(config('services.twilio.sid')) && filled(config('services.twilio.token')) && filled($this->systemConfig->setting('APP_SETTINGS', 'sms.sender')),
            default => false,
        };
    }

    /** @throws Exception 503 when SMS is off or not configured, 502 when the provider refuses the message */
    public function send(string $phone, string $message): void
    {
        if (! $this->isReady()) {
            throw new Exception('SMS is switched off or not configured.', 503);
        }

        if ($this->systemConfig->setting('APP_SETTINGS', 'sms.provider') === 'log') {
            // Development only: the message lands in storage/logs instead of a phone.
            Log::info("SMS to {$phone}: {$message}");

            return;
        }

        $sid = (string) config('services.twilio.sid');
        $response = Http::asForm()->timeout(10)->withoutRedirecting()->withBasicAuth($sid, (string) config('services.twilio.token'))
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", ['To' => $phone, 'From' => $this->systemConfig->setting('APP_SETTINGS', 'sms.sender'), 'Body' => $message]);

        if ($response->failed()) {
            throw new Exception('The SMS provider refused the message: ' . ($response->json('message') ?? $response->status()), 502);
        }
    }
}
