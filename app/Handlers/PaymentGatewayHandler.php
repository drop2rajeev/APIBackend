<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Exceptions\ApiException;
use App\Models\ClientIntegration;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Calls a client's own payment gateway (Razorpay Payment Links) with its encrypted keys: HTTPS to the fixed API host, no redirects, short timeouts; keys never logged.
 */
#[Singleton]
final class PaymentGatewayHandler
{
    private const RAZORPAY_API = 'https://api.razorpay.com/v1';

    private const TIMEOUT_SECONDS = 8;

    /**
     * A payment link; the gateway texts / emails it to the customer when a phone / email is given.
     *
     * @param  array{amount: float, reference: string, description: string, name: string, phone: ?string, email: ?string, expires_at: int, link_key: string}  $link
     * @return array{gateway_link_id: string, short_url: string}
     */
    public function createLink(ClientIntegration $integration, array $link): array
    {
        $response = $this->send($integration, 'post', '/payment_links', [
            'amount' => (int) round($link['amount'] * 100),
            'currency' => 'INR',
            'reference_id' => $link['reference'],
            'description' => $link['description'],
            'expire_by' => $link['expires_at'],
            'customer' => array_filter(['name' => $link['name'], 'contact' => $link['phone'], 'email' => $link['email']]),
            'notify' => ['sms' => $link['phone'] !== null, 'email' => $link['email'] !== null],
            'reminder_enable' => true,
            'notes' => ['link_key' => $link['link_key']],
        ]);

        return ['gateway_link_id' => (string) $response->json('id'), 'short_url' => (string) $response->json('short_url')];
    }

    public function cancelLink(ClientIntegration $integration, string $gatewayLinkId): void
    {
        $this->send($integration, 'post', '/payment_links/'.rawurlencode($gatewayLinkId).'/cancel');
    }

    /** "Test" button: one cheap read proves the keys; the error is kept short and never echoes a key. */
    public function testKeys(ClientIntegration $integration): ?string
    {
        try {
            $this->send($integration, 'get', '/payment_links', ['count' => 1]);

            return null;
        } catch (ApiException $exception) {
            return $exception->getMessage();
        }
    }

    /** Razorpay signs the raw body with the webhook secret (HMAC-SHA256, hex). */
    public function isSignedWebhook(ClientIntegration $integration, string $rawBody, string $signature): bool
    {
        $secret = (string) ($integration->credentials['webhook_secret'] ?? '');

        return $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    private function send(ClientIntegration $integration, string $method, string $path, array $body = []): Response
    {
        $credentials = $integration->credentials;

        try {
            $response = $this->client($credentials['key_id'] ?? '', $credentials['key_secret'] ?? '')->{$method}(self::RAZORPAY_API.$path, $body);
        } catch (ConnectionException) {
            throw new ApiException('Razorpay did not answer. Try again in a minute.', 502);
        }

        if ($response->status() === 401) {
            throw new ApiException('Razorpay refused the keys: check the key id and secret in Settings → Integrations.', 422);
        }
        if ($response->failed()) {
            $reason = mb_substr((string) $response->json('error.description', 'unknown error'), 0, 150);

            throw new ApiException("Razorpay could not do it: {$reason}", 502);
        }

        return $response;
    }

    private function client(string $keyId, string $keySecret): PendingRequest
    {
        return Http::withBasicAuth($keyId, $keySecret)
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(self::TIMEOUT_SECONDS);
    }
}
