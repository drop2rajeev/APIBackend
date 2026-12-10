<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\IntegrationRequest;
use App\Services\Client\IntegrationService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Settings → Integrations; owner only (routes/client.php).
 */
final class IntegrationController extends Controller
{
    public function __construct(private readonly IntegrationService $integrationService) {}

    public function index(): JsonResponse
    {
        try {
            return $this->respondSuccess($this->integrationService->listIntegrations(), 'Integrations');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the integrations.');
        }
    }

    public function update(IntegrationRequest $request, string $channel, string $provider): JsonResponse
    {
        try {
            $integration = $this->integrationService->saveIntegration($channel, $provider, $request->validated());
            $message = $integration['last_test_error'] ? 'Saved, but the test failed: '.$integration['last_test_error'] : 'Saved and tested.';

            return $this->respondSuccess($integration, $message);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the integration.');
        }
    }
}
