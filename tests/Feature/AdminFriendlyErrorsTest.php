<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** A rate-limited (429) or expired (419) admin form goes back to the same page with a message, never a bare error page; the API keeps JSON. */
final class AdminFriendlyErrorsTest extends TestCase
{
    private function render(\Throwable $e, string $uri, array $input = []): mixed
    {
        $request = Request::create($uri, 'POST', $input);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        return app(ExceptionHandler::class)->render($e, $request);
    }

    public function test_throttled_admin_form_returns_with_wait_seconds_and_keeps_email_only(): void
    {
        $response = $this->render(new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 42]), '/admin/login', ['email' => 'a@b.test', 'password' => 'secret']);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Too many attempts. Please wait 42 seconds and try again.', session('error'));
        $this->assertSame('a@b.test', session('_old_input.email'));
        $this->assertNull(session('_old_input.password'));
    }

    public function test_expired_admin_form_returns_with_message(): void
    {
        $response = $this->render(new HttpException(419, 'CSRF token mismatch.'), '/admin/system-config');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Your session expired. Please try again.', session('error'));
    }

    public function test_api_keeps_json_429(): void
    {
        $response = $this->render(new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 5]), '/api/v1/auth/login');

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('5', $response->headers->get('Retry-After'));
    }
}
