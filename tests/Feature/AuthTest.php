<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\AuthService;
use Exception;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialUser;
use Mockery;
use Tests\TestCase;

/** Sign-in of admins and users: tokens never cross portals, refresh tokens only refresh, every wrong detail gets the same answer. */
final class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.notification.mail_test_to' => 'test-inbox@example.test']);
        // A frozen clock keeps exact waits (Retry-After 30 / 269) from flaking when a second ticks mid-test; travel() still moves it.
        $this->freezeTime();
    }

    public function test_user_signs_in_with_email_only(): void
    {
        $user = User::factory()->create(['phone' => '+919876543210']);

        $this->postJson('/api/v1/auth/login', ['email' => strtoupper($user->email), 'password' => 'password'])->assertOk()->assertJsonPath('data.person.type', 'user');
        // A phone is contact only, never a sign-in.
        $this->postJson('/api/v1/auth/login', ['email' => '+919876543210', 'password' => 'password'])->assertStatus(422);
    }

    public function test_wrong_details_all_get_the_same_answer(): void
    {
        $user = User::factory()->create();

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nope'])->assertStatus(401)->json('message');
        $noAccount = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'nope'])->assertStatus(401)->json('message');

        $this->assertSame($wrongPassword, $noAccount);
    }

    public function test_admin_and_user_tokens_never_cross_portals(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();

        $adminToken = $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk()->json('data.access_token');
        $userToken = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('data.access_token');

        $this->withToken($adminToken)->getJson('/api/v1/admin/auth/my-profile')->assertOk()->assertJsonPath('data.type', 'admin');
        $this->resetAuth()->withToken($adminToken)->getJson('/api/v1/auth/my-profile')->assertForbidden();
        $this->resetAuth()->withToken($userToken)->getJson('/api/v1/admin/auth/my-profile')->assertForbidden();
        // A user's email cannot sign in to the admin portal.
        $this->resetAuth()->postJson('/api/v1/admin/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(401);
    }

    public function test_client_portal_routes_take_only_a_user_access_token(): void
    {
        // routes/client.php has no route yet: this one carries the same middleware as its group.
        Route::middleware(['api', 'auth:sanctum', 'abilities:user'])->get('/api/v1/client/ping', fn (): string => 'ok');
        $admin = $this->admin();
        $user = User::factory()->create();
        $session = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('data');
        $adminToken = $this->resetAuth()->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk()->json('data.access_token');

        $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/client/ping')->assertOk();
        $this->resetAuth()->withToken($adminToken)->getJson('/api/v1/client/ping')->assertForbidden();
        $this->resetAuth()->withToken($session['refresh_token'])->getJson('/api/v1/client/ping')->assertForbidden();
        $this->resetAuth()->getJson('/api/v1/client/ping')->assertUnauthorized();
    }

    public function test_inactive_admin_cannot_sign_in(): void
    {
        $admin = $this->admin(['is_active' => false]);

        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertStatus(401);
    }

    public function test_refresh_token_only_refreshes_and_is_single_use(): void
    {
        $user = User::factory()->create();
        $session = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_id' => 'phone-1', 'device_type' => 'android', 'push_token' => 'fcm-1'])->json('data');

        $this->withToken($session['refresh_token'])->getJson('/api/v1/auth/my-profile')->assertForbidden();

        $renewed = $this->resetAuth()->withToken($session['refresh_token'])->postJson('/api/v1/auth/refresh')->assertOk()->json('data');
        $this->resetAuth()->withToken($session['refresh_token'])->postJson('/api/v1/auth/refresh')->assertUnauthorized();
        $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile')->assertUnauthorized();
        $this->resetAuth()->withToken($renewed['access_token'])->getJson('/api/v1/auth/my-profile')->assertOk();

        // The device and its push token carry over to the new pair.
        $this->assertSame(2, PersonalAccessToken::query()->where('device_id', 'phone-1')->where('push_token', 'fcm-1')->count());
    }

    public function test_logout_ends_only_this_device_and_a_new_sign_in_replaces_the_same_device(): void
    {
        $user = User::factory()->create();
        $login = fn (string $device) => $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_id' => $device])->json('data');

        $phone = $login('phone');
        $login('phone');
        $laptop = $login('laptop');
        $this->assertSame(4, PersonalAccessToken::query()->count());

        $this->resetAuth()->withToken($laptop['access_token'])->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(2, PersonalAccessToken::query()->count());
        $this->resetAuth()->withToken($phone['access_token'])->getJson('/api/v1/auth/my-profile')->assertUnauthorized();
    }

    public function test_logout_all_ends_every_device_of_that_person_only(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $login = fn (User $person, string $device) => $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => $person->email, 'password' => 'password', 'device_id' => $device])->json('data');

        $phone = $login($user, 'phone');
        $laptop = $login($user, 'laptop');
        $login($other, 'phone');

        $this->resetAuth()->withToken($phone['access_token'])->postJson('/api/v1/auth/logout-all')->assertOk();

        $this->resetAuth()->withToken($laptop['access_token'])->getJson('/api/v1/auth/my-profile')->assertUnauthorized();
        $this->resetAuth()->withToken($laptop['refresh_token'])->postJson('/api/v1/auth/refresh')->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(2, $other->tokens()->count());
    }

    public function test_register_ignores_a_phone_so_it_never_reveals_who_owns_one(): void
    {
        User::factory()->create(['phone' => '+919876543210']);

        $this->postJson('/api/v1/auth/register', ['name' => 'New', 'email' => 'new@example.test', 'phone' => '+919876543210', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass'])->assertCreated();

        $this->assertNull(User::query()->where('email', 'new@example.test')->value('phone'));
    }

    public function test_register_gives_no_tokens_and_sends_the_verify_link(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Rajeev Gupta', 'email' => 'Rajeev@Example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass'])
            ->assertCreated()->assertJsonMissingPath('data.access_token');
        $this->postJson('/api/v1/auth/register', ['name' => 'Rajeev Gupta', 'email' => 'other@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass'])->assertCreated();

        $this->assertSame('rajeev@example.test', User::query()->whereKeyNot(User::AUTOMATED_SYSTEM_ID)->first()->email);
        $this->assertSame(2, Notification::query()->where('event_name', 'verify_email')->count());
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_register_with_a_taken_email_answers_the_same_and_tells_the_owner(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.test', 'password' => 'owner-pass']);
        $payload = ['name' => 'Someone', 'email' => 'Owner@Example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass'];

        $this->postJson('/api/v1/auth/register', $payload)->assertCreated();

        $this->assertSame(1, User::query()->whereKeyNot(User::AUTOMATED_SYSTEM_ID)->count());
        $this->assertSame('register_existing_email', Notification::query()->sole()->event_name);
        // The owner's password is untouched.
        $this->postJson('/api/v1/auth/login', ['email' => $owner->email, 'password' => 'owner-pass'])->assertOk();
    }

    public function test_four_wrong_passwords_lock_the_account_from_any_ip_for_5_minutes_and_show_tries_left(): void
    {
        $user = User::factory()->create();
        $wrong = fn (string $email, string $ip) => $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'wrong']);

        $wrong($user->email, '10.0.0.1')->assertStatus(401)->assertJsonPath('message', 'Invalid sign-in details. 3 attempts left before sign-in is locked for 5 minutes.');
        $wrong($user->email, '10.0.0.2')->assertStatus(401)->assertJsonPath('message', 'Invalid sign-in details. 2 attempts left before sign-in is locked for 5 minutes.');
        $wrong($user->email, '10.0.0.3')->assertStatus(401)->assertJsonPath('message', 'Invalid sign-in details. 1 attempt left before sign-in is locked for 5 minutes.');
        $wrong($user->email, '10.0.0.4')->assertStatus(429)->assertHeader('Retry-After', '300');

        // Even the right password from a new IP waits, and the lock costs no query.
        $this->assertSame(0, $this->countQueries(fn () => $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429)));

        // An email without an account counts and locks the same way, so neither reveals one.
        $wrong('nobody@example.test', '10.0.2.1')->assertStatus(401)->assertJsonPath('message', 'Invalid sign-in details. 3 attempts left before sign-in is locked for 5 minutes.');
        $wrong('nobody@example.test', '10.0.2.2')->assertStatus(401);
        $wrong('nobody@example.test', '10.0.2.3')->assertStatus(401);
        $wrong('nobody@example.test', '10.0.2.4')->assertStatus(429);

        $this->travel(301)->seconds();
        $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.1.2'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_lock_answer_carries_retry_after_and_a_password_reset_lifts_it(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 4) as $attempt) {
            $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => "10.0.4.{$attempt}"])
                ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $retryAfter = (int) $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.5.1'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429)->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);

        /** @var PasswordBroker $broker */
        $broker = Password::broker('users');
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $broker->createToken($user), 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();

        $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.5.2'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'new-password'])->assertOk();
    }

    public function test_two_racing_refreshes_with_one_token_let_only_the_first_win(): void
    {
        $user = User::factory()->create();
        $session = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data');
        // Both requests passed the guard before either deleted the token: the same row in hand twice.
        $refreshToken = PersonalAccessToken::findToken($session['refresh_token']);
        $authService = app(AuthService::class);

        $winner = $authService->refresh($user, $refreshToken, []);

        try {
            $authService->refresh($user, $refreshToken, []);
            $this->fail('A used refresh token renewed the session twice.');
        } catch (Exception $exception) {
            $this->assertSame(401, $exception->getCode());
        }

        // The winner's pair survives the loser.
        $this->assertSame(2, $user->tokens()->count());
        $this->resetAuth()->withToken($winner['tokens']['access_token'])->getJson('/api/v1/auth/my-profile')->assertOk();
    }

    public function test_admin_sign_in_on_the_same_device_replaces_its_old_pair_in_one_delete(): void
    {
        $admin = $this->admin();
        $login = fn (string $device) => $this->resetAuth()->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password', 'device_id' => $device])->assertOk();

        $login('browser-1');
        $queries = $this->countQueries(fn () => $login('browser-1'));
        $login('browser-2');

        // The admin by email + the audit-log INSERT + one DELETE of the device's old pair + the two token INSERTs.
        $this->assertSame(5, $queries);
        $this->assertSame(['browser-1', 'browser-1', 'browser-2', 'browser-2'], $admin->tokens()->orderBy('device_id')->pluck('device_id')->all());
    }

    public function test_forgot_password_does_the_same_request_work_whether_or_not_the_account_exists(): void
    {
        $user = User::factory()->create();
        Queue::fake();

        $known = $this->countQueries(fn () => $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk());
        $unknown = $this->countQueries(fn () => $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk());

        // No lookup, no token, no email in the request itself: only one queued job each.
        $this->assertSame([0, 0], [$known, $unknown]);
        Queue::assertPushed(CallQueuedClosure::class, 2);
    }

    public function test_register_with_a_taken_email_tells_the_owner_at_most_once_an_hour(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);
        $payload = ['name' => 'Someone', 'email' => 'owner@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass'];

        foreach (range(1, 3) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.1.0.{$attempt}"])->postJson('/api/v1/auth/register', $payload)->assertCreated();
        }

        $this->assertSame(1, Notification::query()->where('event_name', 'register_existing_email')->count());
    }

    public function test_one_network_trying_many_emails_waits_with_its_own_message(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => "a{$attempt}@example.test"])->assertOk();
        }

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a11@example.test'])->assertStatus(429)->assertHeader('Retry-After', '60')
            ->assertJsonPath('message', 'Too many requests from your network. Try again in 1 minute.');
        // Each endpoint keeps its own count, and admin and user never share one.
        $this->postJson('/api/v1/admin/auth/forgot-password', ['email' => 'a11@example.test'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => 'a11@example.test', 'password' => 'wrong'])->assertStatus(401);
    }

    public function test_devices_sharing_one_network_refresh_without_blocking_each_other(): void
    {
        $sessions = User::factory()->count(12)->create()->map(fn (User $user) => $this->resetAuth()
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('data'));

        foreach ($sessions as $session) {
            $this->resetAuth()->withToken($session['refresh_token'])->postJson('/api/v1/auth/refresh')->assertOk();
        }
    }

    public function test_hidden_clear_limits_exists_only_on_local_or_staging_and_unlocks_every_email(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong']);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong']);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong']);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertStatus(429);

        $this->postJson('/api/v1/dev/clear-limits')->assertNotFound();

        // As routes/api.php loads it, on a local setup.
        $this->app['env'] = 'local';
        Route::middleware('api')->prefix('api')->name('dev.')->group(base_path('routes/dev.php'));
        $this->postJson('/api/v1/dev/clear-limits')->assertOk()->assertJsonPath('data', true);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_every_response_carries_the_security_headers(): void
    {
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong']);

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_unverified_user_or_admin_gets_no_tokens_only_a_new_link(): void
    {
        $user = User::factory()->unverified()->create();
        $admin = $this->admin(['email_verified_at' => null]);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertForbidden();
        // A wrong password still gets the generic answer and no email.
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nope'])->assertStatus(401);

        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertSame(2, Notification::query()->where('event_name', 'verify_email')->count());
    }

    public function test_verify_links_go_30_seconds_apart_and_lock_5_minutes_after_3(): void
    {
        $user = User::factory()->unverified()->create();
        $signIn = fn () => $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password']);

        $signIn()->assertForbidden();
        $signIn()->assertStatus(429)->assertHeader('Retry-After', '30');

        $this->travel(31)->seconds();
        $signIn()->assertForbidden();
        $this->travel(31)->seconds();
        $signIn()->assertForbidden();
        $this->travel(31)->seconds();
        $signIn()->assertStatus(429)->assertHeader('Retry-After', '269');
        $this->assertSame(3, Notification::query()->where('event_name', 'verify_email')->count());

        $this->travel(5)->minutes();
        $signIn()->assertForbidden();
        $this->assertSame(4, Notification::query()->where('event_name', 'verify_email')->count());
    }

    public function test_reset_links_go_30_seconds_apart_and_lock_5_minutes_after_3_for_any_email(): void
    {
        foreach (['nobody@example.test', User::factory()->create()->email] as $email) {
            $forgot = fn () => $this->postJson('/api/v1/auth/forgot-password', ['email' => $email]);

            $forgot()->assertOk();
            $forgot()->assertStatus(429)->assertHeader('Retry-After', '30');
            $this->travel(31)->seconds();
            $forgot()->assertOk();
            $this->travel(31)->seconds();
            $forgot()->assertOk();
            $this->travel(31)->seconds();
            $forgot()->assertStatus(429)->assertHeader('Retry-After', '269');
            $this->travel(5)->minutes();
            $forgot()->assertOk();
        }
    }

    public function test_signed_link_verifies_only_its_own_portal_then_sign_in_works(): void
    {
        $user = User::factory()->unverified()->create();
        $admin = $this->admin(['email_verified_at' => null]);
        $userUrl = URL::temporarySignedRoute('v1.auth.verify-email', now()->addHour(), ['id' => $user->user_id, 'hash' => sha1($user->email)]);
        $adminUrl = URL::temporarySignedRoute('admin.v1.auth.verify-email', now()->addHour(), ['id' => $admin->admin_id, 'hash' => sha1($admin->email)]);

        $this->getJson($userUrl.'x')->assertForbidden();
        // A signature is bound to its route, so a user link never verifies an admin.
        $this->getJson(str_replace('/api/v1/auth/', '/api/v1/admin/auth/', $userUrl))->assertForbidden();

        $this->getJson($userUrl)->assertOk();
        $this->getJson($adminUrl)->assertOk();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
    }

    public function test_admin_create_sends_a_link_and_admin_verify_marks_the_email(): void
    {
        $this->artisan('admin:create', ['email' => 'Boss@Example.test', 'name' => 'Boss'])
            ->expectsQuestion('Password (min 8 characters)', 'secret-pass')->assertSuccessful();

        $admin = Admin::query()->whereKeyNot(Admin::AUTOMATED_SYSTEM_ID)->sole();
        $this->assertNull($admin->email_verified_at);
        $this->assertSame('verify_email', Notification::query()->sole()->event_name);

        $this->artisan('admin:verify', ['email' => 'boss@example.test'])->assertSuccessful();
        $this->artisan('admin:verify', ['email' => 'nobody@example.test'])->assertFailed();
        $this->assertNotNull($admin->fresh()->email_verified_at);
    }

    public function test_password_reset_for_users_and_admins_signs_every_device_out(): void
    {
        $user = User::factory()->create();
        $admin = $this->admin(['email' => $user->email]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk();
        $this->postJson('/api/v1/admin/auth/forgot-password', ['email' => $admin->email])->assertOk();
        $this->assertSame(2, Notification::query()->where('event_name', 'reset_password')->count());

        /** @var PasswordBroker $userBroker */
        $userBroker = Password::broker('users');
        /** @var PasswordBroker $adminBroker */
        $adminBroker = Password::broker('admins');
        $userToken = $userBroker->createToken($user);
        $adminToken = $adminBroker->createToken($admin);

        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $adminToken, 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertStatus(422);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $userToken, 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();
        $this->postJson('/api/v1/admin/auth/reset-password', ['email' => $admin->email, 'token' => $adminToken, 'password' => 'admin-new-pass', 'password_confirmation' => 'admin-new-pass'])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'new-password'])->assertOk();
        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'admin-new-pass'])->assertOk();
    }

    public function test_google_sign_in_signs_up_a_client_but_never_an_admin(): void
    {
        config(['services.socialite.google' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']]);
        $this->fakeGoogleUser('new.person@example.test');

        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc', 'state' => $this->socialState('user')])->assertOk()->assertJsonPath('data.person.email_verified', true);
        $this->postJson('/api/v1/admin/auth/social/google/callback', ['code' => 'abc', 'state' => $this->socialState('admin')])->assertStatus(401);
        $this->assertSame(0, Admin::query()->whereKeyNot(Admin::AUTOMATED_SYSTEM_ID)->count());
    }

    public function test_social_callback_needs_a_fresh_state_issued_for_its_own_portal(): void
    {
        config(['services.socialite.google' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']]);
        $this->fakeGoogleUser('new.person@example.test');
        $userState = $this->socialState('user');

        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc'])->assertStatus(422);
        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc', 'state' => 'forged'])->assertStatus(401);
        $this->postJson('/api/v1/admin/auth/social/google/callback', ['code' => 'abc', 'state' => $userState])->assertStatus(401);

        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc', 'state' => $userState])->assertStatus(401);
        $this->assertSame(0, User::query()->whereKeyNot(User::AUTOMATED_SYSTEM_ID)->count());
    }

    public function test_a_social_state_signs_in_only_once(): void
    {
        config(['services.socialite.google' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']]);
        $this->fakeGoogleUser('new.person@example.test');
        $state = $this->socialState('user');

        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc', 'state' => $state])->assertOk();
        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc', 'state' => $state])->assertStatus(401);
    }

    public function test_google_sign_in_drops_a_password_set_before_the_email_was_proven(): void
    {
        config(['services.socialite.google' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']]);
        // Someone registered the owner's email with their own password and never verified it.
        $user = User::factory()->unverified()->create(['email' => 'owner@example.test', 'password' => 'attacker-pass']);
        $this->fakeGoogleUser('owner@example.test');

        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc', 'state' => $this->socialState('user')])->assertOk();

        $this->assertNull($user->fresh()->password);
        $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => 'owner@example.test', 'password' => 'attacker-pass'])->assertStatus(401);
    }

    public function test_switched_off_provider_is_not_available(): void
    {
        config(['services.socialite.github.enabled' => false]);

        $this->getJson('/api/v1/auth/social/github/redirect')->assertNotFound();
        $this->getJson('/api/v1/auth/social/facebook/redirect')->assertNotFound();
    }

    public function test_social_providers_lists_only_enabled_and_configured_ones(): void
    {
        config([
            'services.socialite.google' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret'],
            'services.socialite.github' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => ''],
        ]);

        $this->getJson('/api/v1/admin/auth/social/providers')->assertOk()->assertJsonPath('data', ['google']);
        $this->getJson('/api/v1/auth/social/providers')->assertOk()->assertJsonPath('data', ['google']);

        config(['services.socialite.google.enabled' => false]);

        $this->getJson('/api/v1/admin/auth/social/providers')->assertOk()->assertJsonPath('data', []);
    }

    public function test_db_queries_stay_minimal(): void
    {
        $user = User::factory()->create();
        $session = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data');
        $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile');

        // Signed in: token by primary key + its user; last_used_at was set at sign-in, so even the first request writes nothing.
        $this->assertSame(2, $this->countQueries(fn () => $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile')->assertOk()));
        // Login: the user by one indexed column, one UNION for the workplaces, the two token INSERTs (+ one DELETE when a device_id is sent).
        $this->assertSame(4, $this->countQueries(fn () => $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()));
        // Refresh: token + its user, one DELETE of the old pair, two INSERTs; no last_used_at write on a token about to go.
        $this->travel(10)->minutes();
        $renewed = [];
        $this->assertSame(5, $this->countQueries(function () use ($session, &$renewed): void {
            $renewed = $this->resetAuth()->withToken($session['refresh_token'])->postJson('/api/v1/auth/refresh')->assertOk()->json('data');
        }));
        // Logout: token + its user, one DELETE.
        $this->assertSame(3, $this->countQueries(fn () => $this->resetAuth()->withToken($renewed['access_token'])->postJson('/api/v1/auth/logout')->assertOk()));
    }

    private function admin(array $attributes = []): Admin
    {
        return Admin::query()->create([
            'name' => 'Admin', 'email' => 'admin'.random_int(1000, 9999).'@example.test',
            'password' => 'password', 'email_verified_at' => now(), ...$attributes,
        ]);
    }

    private function fakeGoogleUser(string $email): void
    {
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('with')->andReturnSelf();
        $provider->shouldReceive('redirect')->andReturn(new RedirectResponse('https://accounts.google.com/o/oauth2/auth'));
        $provider->shouldReceive('user')->andReturn((new SocialUser)->setRaw(['email_verified' => true])->map(['name' => 'New Person', 'email' => $email]));
        Socialite::shouldReceive('buildProvider')->andReturn($provider);
    }

    /** The state the redirect endpoint hands the frontend, as the frontend would keep it. */
    private function socialState(string $audience): string
    {
        $prefix = $audience === 'admin' ? '/api/v1/admin' : '/api/v1';

        return $this->getJson("{$prefix}/auth/social/google/redirect")->assertOk()->json('data.state');
    }

    /** A fresh guard and no leftover bearer header per request, as in production (the test client keeps both otherwise). */
    private function resetAuth(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this;
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
