<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ApplicationLog;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** Admin → Audit log: what admin sign-ins write, and the list only admins can read. */
final class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.notification.mail_test_to' => 'test-inbox@example.test']);
        // A frozen clock keeps exact waits (Retry-After 30 / 269) from flaking when a second ticks mid-test; travel() still moves it.
        $this->freezeTime();
    }

    public function test_every_admin_sign_in_outcome_is_logged_with_its_reason_and_never_the_password(): void
    {
        $admin = $this->admin();

        $this->postJson('/api/v1/admin/auth/login', ['email' => 'stranger@example.test', 'password' => 'secret-guess'])->assertStatus(401);
        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'wrong-pass'])->assertStatus(401);
        $session = $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk()->json('data');
        $this->withToken($session['access_token'])->postJson('/api/v1/admin/auth/logout')->assertOk();

        $logs = ApplicationLog::query()->orderBy('application_log_id')->get();
        $this->assertSame(
            [[null, 'failed', 'unknown_email'], [$admin->admin_id, 'failed', 'wrong_password'], [$admin->admin_id, 'signed_in', null], [$admin->admin_id, 'signed_out', null]],
            $logs->map(fn (ApplicationLog $log) => [$log->admin_id, $log->action, $log->changed_values['reason'] ?? null])->all(),
        );
        $this->assertSame('stranger@example.test', $logs[0]->changed_values['email']);
        $this->assertSame('127.0.0.1', $logs[0]->ip_address);
        $this->assertStringNotContainsString('secret-guess', (string) json_encode($logs->pluck('changed_values')));
    }

    public function test_reset_and_lock_and_verify_are_logged_too(): void
    {
        $admin = $this->admin(['email_verified_at' => null]);

        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertForbidden();
        $this->postJson('/api/v1/admin/auth/forgot-password', ['email' => $admin->email])->assertOk();
        /** @var PasswordBroker $broker */
        $broker = Password::broker('admins');
        $this->postJson('/api/v1/admin/auth/reset-password', ['email' => $admin->email, 'token' => $broker->createToken($admin), 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();

        $this->assertSame(
            ['failed', 'reset_link_requested', 'password_reset'],
            ApplicationLog::query()->orderBy('application_log_id')->pluck('action')->all(),
        );
        $this->assertSame('email_not_verified', ApplicationLog::query()->value('changed_values')['reason']);
    }

    public function test_a_failed_sign_in_is_never_pinned_on_the_admin_whose_token_the_browser_still_sends(): void
    {
        $token = $this->signIn($this->admin())['access_token'];

        $this->resetAuth()->withToken($token)->postJson('/api/v1/admin/auth/login', ['email' => 'stranger@example.test', 'password' => 'guess'])->assertStatus(401);

        $this->assertNull(ApplicationLog::query()->latest('application_log_id')->value('admin_id'));
    }

    public function test_an_admin_sign_in_costs_one_insert_and_reads_nothing_from_the_log(): void
    {
        $admin = $this->admin();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->signIn($admin);
        $logQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'application_logs'));
        DB::disableQueryLog();

        $this->assertCount(1, $logQueries);
        $this->assertStringStartsWith('insert', strtolower($logQueries->first()));
    }

    public function test_a_write_is_pinned_only_on_the_admin_the_request_signed_in_as(): void
    {
        $admin = $this->admin();
        auth('sanctum')->setUser($admin);
        ApplicationLog::record('sign_in', 'signed_in', 5);
        auth('sanctum')->setUser(User::factory()->create());
        ApplicationLog::record('sign_in', 'signed_in', 6);

        $this->assertSame([$admin->admin_id, null], ApplicationLog::query()->orderBy('application_log_id')->pluck('admin_id')->all());
    }

    public function test_secret_keys_are_dropped_whatever_their_case_or_depth(): void
    {
        ApplicationLog::record('sign_in', 'failed', null, [
            'email' => 'a@example.test', 'Password' => 'p1', 'newPassword' => 'p2', 'ACCESS_TOKEN' => 't1', 'api_key' => 'k1',
            'nested' => ['client_secret' => 's1', 'state' => 'st', 'reason' => 'kept'],
        ]);

        $this->assertSame(['email' => 'a@example.test', 'nested' => ['reason' => 'kept']], ApplicationLog::query()->value('changed_values'));
    }

    public function test_a_user_sign_in_writes_no_audit_row(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

        $this->assertSame(0, ApplicationLog::query()->count());
    }

    public function test_only_an_admin_access_token_reads_the_log(): void
    {
        $user = User::factory()->create();
        $userToken = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.access_token');
        $adminSession = $this->signIn($this->admin());

        $this->getJson('/api/v1/admin/audit-logs')->assertUnauthorized();
        $this->resetAuth()->withToken($userToken)->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->resetAuth()->withToken($adminSession['refresh_token'])->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->resetAuth()->withToken($adminSession['access_token'])->getJson('/api/v1/admin/audit-logs')->assertOk();
    }

    public function test_list_filters_pages_by_cursor_in_two_queries_and_never_counts(): void
    {
        $admin = $this->admin();
        $token = $this->signIn($admin)['access_token'];
        ApplicationLog::query()->delete();
        foreach (range(1, AuditLogService::PAGE_SIZE + 5) as $number) {
            ApplicationLog::query()->create(['admin_id' => $admin->admin_id, 'module_name' => 'sign_in', 'action' => $number % 2 === 0 ? 'failed' : 'signed_in', 'record_id' => $number]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs')->assertOk();
        $logQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'application_logs') || str_contains($sql, '`admins`'));
        DB::disableQueryLog();

        $this->assertCount(AuditLogService::PAGE_SIZE, $first->json('data'));
        $this->assertSame('Sign-in', $first->json('data.0.module_label'));
        $this->assertFalse($logQueries->contains(fn (string $sql) => str_contains(strtolower($sql), 'count(')));
        $second = $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?before_id='.$first->json('meta.next_before_id'))->assertOk();
        $this->assertCount(5, $second->json('data'));
        $this->assertNull($second->json('meta.next_before_id'));

        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?module_name=sign_in&action=failed&record_id=10')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.record_id', 10);
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?module_name=orders')->assertStatus(422);
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?action=failed')->assertOk()->assertJsonCount(27, 'data');
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?to='.now()->toDateString())->assertOk();
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?from='.now()->addDay()->toDateString())->assertOk()->assertJsonCount(0, 'data');
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->assertJsonCount(AuditLogService::PAGE_SIZE, 'data');
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs?from=2026-12-07&to=2026-12-01')->assertStatus(422);
    }

    public function test_filters_come_from_the_backend(): void
    {
        $admin = $this->admin();

        $this->resetAuth()->withToken($this->signIn($admin)['access_token'])->getJson('/api/v1/admin/audit-logs/filters')
            ->assertOk()
            ->assertJsonPath('data.modules.0', ['value' => 'sign_in', 'label' => 'Sign-in'])
            ->assertJsonPath('data.actions.sign_in.1', ['value' => 'failed', 'label' => 'Failed'])
            ->assertJsonPath('data.admins.0.email', $admin->email);
    }

    public function test_a_public_ip_is_looked_up_once_and_then_served_from_the_cache(): void
    {
        Cache::flush();
        Http::fake(['ip-api.com/*' => Http::response([
            'status' => 'success', 'continent' => 'Asia', 'country' => 'India', 'countryCode' => 'IN', 'regionName' => 'Maharashtra', 'city' => 'Mumbai',
            'district' => '', 'zip' => '400001', 'lat' => 19.07, 'lon' => 72.87, 'timezone' => 'Asia/Kolkata', 'offset' => 19800, 'currency' => 'INR',
            'isp' => 'Example ISP', 'org' => '', 'as' => 'AS9829 Example', 'asname' => 'EXAMPLE', 'reverse' => '', 'mobile' => false, 'proxy' => false, 'hosting' => true, 'query' => '8.8.8.8',
        ])]);
        $token = $this->signIn($this->admin())['access_token'];

        for ($request = 1; $request <= 2; $request++) {
            $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs/ip/8.8.8.8')
                ->assertOk()
                ->assertJsonPath('data.city', 'Mumbai')
                ->assertJsonPath('data.country_code', 'IN')
                ->assertJsonPath('data.organisation', null)
                ->assertJsonPath('data.is_hosting', true);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'http://ip-api.com/json/8.8.8.8?fields=') && str_contains($request->url(), 'reverse'));
    }

    public function test_a_private_ip_answers_without_an_outside_call_and_a_bad_one_is_refused(): void
    {
        Http::fake();
        $token = $this->signIn($this->admin())['access_token'];

        foreach (['127.0.0.1', '192.168.1.10', '::1'] as $ip) {
            $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs/ip/'.$ip)->assertOk()->assertJsonPath('data.is_private', true);
        }
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs/ip/999.1.1.1')->assertStatus(422);
        $this->resetAuth()->getJson('/api/v1/admin/audit-logs/ip/8.8.8.8')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_a_failed_lookup_is_a_422_and_is_not_cached(): void
    {
        Cache::flush();
        Http::fake(['ip-api.com/*' => Http::sequence()->push(['status' => 'fail', 'message' => 'quota'])->push(['status' => 'success', 'city' => 'Pune', 'query' => '1.1.1.1'])]);
        $token = $this->signIn($this->admin())['access_token'];

        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs/ip/1.1.1.1')->assertStatus(422);
        $this->resetAuth()->withToken($token)->getJson('/api/v1/admin/audit-logs/ip/1.1.1.1')->assertOk()->assertJsonPath('data.city', 'Pune');
    }

    public function test_rows_past_the_retention_window_are_cleared(): void
    {
        config(['services.audit_log.retention_days' => 365]);
        ApplicationLog::query()->create(['module_name' => 'sign_in', 'action' => 'failed', 'created_at' => now()->subDays(366)]);
        ApplicationLog::query()->create(['module_name' => 'sign_in', 'action' => 'failed', 'created_at' => now()->subDays(10)]);

        $this->assertSame(1, ApplicationLog::clearExpired());
        $this->assertSame(1, ApplicationLog::query()->count());
    }

    private function admin(array $attributes = []): Admin
    {
        return Admin::query()->create([
            'name' => 'Admin', 'email' => 'admin'.random_int(1000, 9999).'@example.test',
            'password' => 'password', 'email_verified_at' => now(), ...$attributes,
        ]);
    }

    /** @return array{access_token: string, refresh_token: string} */
    private function signIn(Admin $admin): array
    {
        return $this->resetAuth()->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk()->json('data');
    }

    /** A fresh guard and no leftover bearer header per request, as in production. */
    private function resetAuth(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this;
    }
}
