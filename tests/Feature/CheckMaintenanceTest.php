<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\CheckMaintenance;
use App\Models\SystemConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** CheckMaintenance against an APP_SETTINGS.maintenance config placed straight in the (array) cache, so no database is needed. */
final class CheckMaintenanceTest extends TestCase
{
    private function run503(array $config, array $input = []): Response
    {
        $this->cacheConfig($config);

        return (new CheckMaintenance())->handle(Request::create('/api/v1/auth/login', 'POST', $input), fn () => response()->json(['ok' => true]));
    }

    /** The cached rows as CachedModel stores them: raw columns, JSON still encoded. */
    private function cacheConfig(array $maintenance): void
    {
        Cache::put(SystemConfig::cacheKey(), [['config_key' => 'APP_SETTINGS', 'config_value' => json_encode(['maintenance' => $maintenance])]], 60);
    }

    public function test_off_passes_through(): void
    {
        $this->assertSame(200, $this->run503(['enabled' => false])->getStatusCode());
    }

    public function test_on_returns_503_with_message_and_retry_after(): void
    {
        $response = $this->run503(['enabled' => true, 'message' => 'Back soon', 'retry_after' => 120]);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('120', $response->headers->get('Retry-After'));
        $this->assertSame('Back soon', json_decode($response->getContent(), true)['message']);
    }

    public function test_passed_end_time_switches_it_off(): void
    {
        $this->assertSame(200, $this->run503(['enabled' => true, 'ends_at' => now()->subMinute()->toIso8601String()])->getStatusCode());
    }

    public function test_future_end_time_drives_retry_after(): void
    {
        $response = $this->run503(['enabled' => true, 'ends_at' => now()->addMinutes(10)->toIso8601String()]);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertEqualsWithDelta(600, (int) $response->headers->get('Retry-After'), 2);
    }

    public function test_client_id_is_trusted_only_on_the_token_route(): void
    {
        $config = ['enabled' => true, 'allow_app_ids' => ['app-allowed']];

        // Any other route: a client_id parameter alone must not get past maintenance.
        $this->assertSame(503, $this->run503($config, ['client_id' => 'app-allowed'])->getStatusCode());

        $this->cacheConfig($config);
        $token = fn (string $clientId) => $this->post('/oauth/token', ['grant_type' => 'password', 'client_id' => $clientId])->getStatusCode();
        $this->assertNotSame(503, $token('app-allowed'));
        $this->assertSame(503, $token('app-other'));
    }
}
