<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ExceptionHandler;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Database errors caused by the payload answer 4xx on MySQL too, not 500 + alert. */
final class ExceptionHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_entry_is_a_409(): void
    {
        $user = User::factory()->create();

        $response = $this->handle(fn () => User::factory()->create(['email' => $user->email]));

        $this->assertSame(409, $response->getStatusCode());
    }

    public function test_too_long_value_is_a_422(): void
    {
        $response = $this->handle(fn () => User::factory()->create(['name' => str_repeat('a', 101)]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('A value is too long', $response->getData(true)['message']);
    }

    public function test_a_real_database_fault_stays_a_500(): void
    {
        $response = $this->handle(fn () => User::query()->where('no_such_column', 1)->first());

        $this->assertSame(500, $response->getStatusCode());
    }

    private function handle(callable $query): JsonResponse
    {
        try {
            $query();
        } catch (QueryException $exception) {
            return app(ExceptionHandler::class)->handle($exception, Request::create('/api/v1/test'));
        }

        $this->fail('The query did not fail.');
    }
}
