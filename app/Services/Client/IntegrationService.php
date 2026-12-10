<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ClientIntegration;
use App\Models\ModuleLog;
use App\Services\BaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Settings → Integrations (owner only): the client's own Razorpay keys, encrypted, masked in every answer, tested before they can be switched on; never deleted, only switched off.
 */
final class IntegrationService extends BaseService
{
    public function listIntegrations(): array
    {
        $rows = $this->applyFilters(ClientIntegration::query(), ['client_id' => $this->clientId()])->orderBy('client_integration_id')->get();

        return [
            'providers' => ClientIntegration::PROVIDERS,
            'integrations' => $rows->map(fn (ClientIntegration $integration): array => $this->format($integration))->all(),
        ];
    }

    /**
     * Save the keys of one provider (a blank secret keeps the saved one), test them, then switch on / off.
     * Switching on needs a passing test; one active account per channel.
     */
    public function saveIntegration(string $channel, string $provider, array $data): array
    {
        $fields = ClientIntegration::PROVIDERS[$channel][$provider] ?? throw new ApiException('That provider cannot be connected yet.', 422);
        $clientId = $this->clientId();

        $integration = $this->applyFilters(ClientIntegration::query(), ['client_id' => $clientId, 'channel' => $channel, 'provider' => $provider])->first()
            ?? new ClientIntegration(['client_id' => $clientId, 'channel' => $channel, 'provider' => $provider, 'credentials' => []]);

        $saved = $integration->credentials ?? [];
        $credentials = [];
        foreach ($fields as $field) {
            $credentials[$field] = trim((string) ($data[$field] ?? '')) ?: ($saved[$field] ?? '');
            if ($credentials[$field] === '') {
                throw ValidationException::withMessages([$field => 'This key is needed.']);
            }
        }

        $integration->credentials = $credentials;
        $integration->settings = ['mode' => str_starts_with($credentials['key_id'], 'rzp_live_') ? 'live' : 'test'];
        $testError = $this->paymentGatewayHandler->testKeys($integration);
        $integration->last_tested_at = now();
        $integration->last_test_error = $testError;

        $wantsActive = (bool) ($data['is_active'] ?? false);
        if ($wantsActive && $testError !== null) {
            throw ValidationException::withMessages(['key_id' => $testError]);
        }

        DB::transaction(function () use ($integration, $wantsActive, $clientId, $channel): void {
            $integration->is_active = $wantsActive;
            $integration->save();
            if ($wantsActive) {
                $this->applyFilters(ClientIntegration::query(), ['client_id' => $clientId, 'channel' => $channel, 'client_integration_id !=' => $integration->client_integration_id])
                    ->update(['is_active' => false]);
            }

            // Only the masked key id and the switch: secrets never reach a log.
            ModuleLog::record('company', 'integration_saved', ['client_id' => $clientId], [
                'provider' => $integration->provider,
                'key_id' => ClientIntegration::mask($integration->credentials['key_id']),
                'is_active' => $wantsActive,
            ]);
        });

        return $this->format($integration);
    }

    private function format(ClientIntegration $integration): array
    {
        $credentials = $integration->credentials ?? [];

        return [
            ...$integration->only(['client_integration_id', 'channel', 'provider', 'settings', 'is_active', 'last_test_error']),
            'last_tested_at' => $integration->last_tested_at?->toIso8601String(),
            'masked' => array_map(ClientIntegration::mask(...), $credentials),
            'webhook_url' => $integration->provider === 'razorpay' ? route('webhooks.razorpay', ['integration' => $integration->client_integration_id]) : null,
        ];
    }

    private function clientId(): int
    {
        return $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);
    }
}
