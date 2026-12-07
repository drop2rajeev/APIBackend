<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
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

        $this->assertSame('rajeev@example.test', User::query()->first()->email);
        $this->assertSame(2, Notification::query()->where('event_name', 'verify_email')->count());
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_register_with_a_taken_email_answers_the_same_and_tells_the_owner(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.test', 'password' => 'owner-pass']);
        $payload = ['name' => 'Someone', 'email' => 'Owner@Example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass'];

        $this->postJson('/api/v1/auth/register', $payload)->assertCreated();

        $this->assertSame(1, User::query()->count());
        $this->assertSame('register_existing_email', Notification::query()->sole()->event_name);
        // The owner's password is untouched.
        $this->postJson('/api/v1/auth/login', ['email' => $owner->email, 'password' => 'owner-pass'])->assertOk();
    }

    public function test_many_wrong_passwords_for_one_account_lock_it_from_any_ip_until_the_window_passes(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 10) as $attempt) {
            $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$attempt}"])
                ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertStatus(401);
        }

        // Even the right password from a new IP waits, and the lock costs no query.
        $this->assertSame(0, $this->countQueries(fn () => $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429)));
        // An email without an account locks the same way, so the lock reveals nothing.
        foreach (range(1, 10) as $attempt) {
            $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => "10.0.2.{$attempt}"])
                ->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertStatus(401);
        }
        $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.3.1'])
            ->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertStatus(429);

        $this->travel(16)->minutes();
        $this->resetAuth()->withServerVariables(['REMOTE_ADDR' => '10.0.1.2'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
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

    public function test_rate_limited_answer_keeps_retry_after(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => "a{$attempt}@example.test"]);
        }

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a6@example.test'])->assertStatus(429)->assertHeader('Retry-After');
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

        $admin = Admin::query()->sole();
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
        $this->assertSame(0, Admin::query()->count());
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
        $this->assertSame(0, User::query()->count());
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

    public function test_db_queries_stay_minimal(): void
    {
        $user = User::factory()->create();
        $session = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data');
        $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile');

        // Signed in: token by primary key + its user; last_used_at was written moments ago, so no write.
        $this->assertSame(2, $this->countQueries(fn () => $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile')->assertOk()));
        // Login: the user by one indexed column + the two token INSERTs.
        $this->assertSame(3, $this->countQueries(fn () => $this->resetAuth()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()));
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
