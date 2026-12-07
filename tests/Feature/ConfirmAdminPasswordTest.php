<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ConfirmAdminPassword;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** The 15-minute password window in front of dangerous admin actions; no database needed. */
final class ConfirmAdminPasswordTest extends TestCase
{
    private function handle(?int $confirmedAt): Response
    {
        $session = new Store('test', new ArraySessionHandler(10));
        $confirmedAt === null || $session->put('admin.password_confirmed_at', $confirmedAt);
        $request = Request::create('/admin/crons/run-command', 'POST', server: ['HTTP_REFERER' => 'http://localhost/admin/crons']);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        $this->app['session']->setId($session->getId());

        return (new ConfirmAdminPassword())->handle($request, fn () => response('ran'));
    }

    public function test_never_confirmed_redirects_to_the_confirm_page(): void
    {
        $response = $this->handle(null);

        $this->assertTrue($response->isRedirect(route('admin.password.confirm')));
    }

    public function test_recent_confirmation_lets_the_action_run(): void
    {
        $this->assertSame('ran', $this->handle(time() - 60)->getContent());
    }

    public function test_confirmation_expires_after_fifteen_minutes(): void
    {
        $this->assertTrue($this->handle(time() - ConfirmAdminPassword::WINDOW_SECONDS - 1)->isRedirect(route('admin.password.confirm')));
    }
}
