<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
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

    public function test_user_signs_in_with_email_but_phone_only_once_verified(): void
    {
        $user = User::factory()->create(['phone' => '+919876543210']);

        $this->postJson('/api/v1/auth/login', ['email_or_phone' => strtoupper($user->email), 'password' => 'password'])->assertOk()->assertJsonPath('data.person.type', 'user');
        // Anything that is neither an email nor a phone matches nobody.
        $this->postJson('/api/v1/auth/login', ['email_or_phone' => 'rajeev', 'password' => 'password'])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email_or_phone' => '+91 98765-43210', 'password' => 'password'])->assertStatus(401);

        $user->forceFill(['phone_verified_at' => now()])->save();
        $this->postJson('/api/v1/auth/login', ['email_or_phone' => '+91 98765-43210', 'password' => 'password'])->assertOk();
    }

    public function test_wrong_details_all_get_the_same_answer(): void
    {
        $user = User::factory()->create();

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'nope'])->assertStatus(401)->json('message');
        $noAccount = $this->postJson('/api/v1/auth/login', ['email_or_phone' => 'nobody@example.test', 'password' => 'nope'])->assertStatus(401)->json('message');

        $this->assertSame($wrongPassword, $noAccount);
    }

    public function test_admin_and_user_tokens_never_cross_portals(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();

        $adminToken = $this->postJson('/api/v1/admin/auth/login', ['email_or_phone' => $admin->email, 'password' => 'password'])->assertOk()->json('data.access_token');
        $userToken = $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password'])->assertOk()->json('data.access_token');

        $this->withToken($adminToken)->getJson('/api/v1/admin/auth/my-profile')->assertOk()->assertJsonPath('data.type', 'admin');
        $this->resetAuth()->withToken($adminToken)->getJson('/api/v1/auth/my-profile')->assertForbidden();
        $this->resetAuth()->withToken($userToken)->getJson('/api/v1/admin/auth/my-profile')->assertForbidden();
        // A user's email cannot sign in to the admin portal.
        $this->resetAuth()->postJson('/api/v1/admin/auth/login', ['email_or_phone' => $user->email, 'password' => 'password'])->assertStatus(401);
    }

    public function test_inactive_admin_cannot_sign_in(): void
    {
        $admin = $this->admin(['is_active' => false]);

        $this->postJson('/api/v1/admin/auth/login', ['email_or_phone' => $admin->email, 'password' => 'password'])->assertStatus(401);
    }

    public function test_refresh_token_only_refreshes_and_is_single_use(): void
    {
        $user = User::factory()->create();
        $session = $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password', 'device_id' => 'phone-1', 'device_type' => 'android', 'push_token' => 'fcm-1'])->json('data');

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
        $login = fn (string $device) => $this->resetAuth()->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password', 'device_id' => $device])->json('data');

        $phone = $login('phone');
        $login('phone');
        $laptop = $login('laptop');
        $this->assertSame(4, PersonalAccessToken::query()->count());

        $this->resetAuth()->withToken($laptop['access_token'])->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(2, PersonalAccessToken::query()->count());
        $this->resetAuth()->withToken($phone['access_token'])->getJson('/api/v1/auth/my-profile')->assertUnauthorized();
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

    public function test_unverified_user_or_admin_gets_no_tokens_only_a_new_link(): void
    {
        $user = User::factory()->unverified()->create();
        $admin = $this->admin(['email_verified_at' => null]);

        $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password'])->assertForbidden();
        $this->postJson('/api/v1/admin/auth/login', ['email_or_phone' => $admin->email, 'password' => 'password'])->assertForbidden();
        // A wrong password still gets the generic answer and no email.
        $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'nope'])->assertStatus(401);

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

        $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/v1/admin/auth/login', ['email_or_phone' => $admin->email, 'password' => 'password'])->assertOk();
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
        $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password']);

        $this->postJson('/api/v1/auth/forgot-password', ['email_or_phone' => $user->email])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email_or_phone' => 'nobody@example.test'])->assertOk();
        $this->postJson('/api/v1/admin/auth/forgot-password', ['email_or_phone' => $admin->email])->assertOk();
        $this->assertSame(2, Notification::query()->where('event_name', 'reset_password')->count());

        $userToken = Password::broker('users')->createToken($user);
        $adminToken = Password::broker('admins')->createToken($admin);

        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $adminToken, 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertStatus(422);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $userToken, 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();
        $this->postJson('/api/v1/admin/auth/reset-password', ['email' => $admin->email, 'token' => $adminToken, 'password' => 'admin-new-pass', 'password_confirmation' => 'admin-new-pass'])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'new-password'])->assertOk();
        $this->postJson('/api/v1/admin/auth/login', ['email_or_phone' => $admin->email, 'password' => 'admin-new-pass'])->assertOk();
    }

    public function test_google_sign_in_signs_up_a_client_but_never_an_admin(): void
    {
        config(['services.socialite.google' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']]);
        $this->fakeGoogleUser('new.person@example.test');

        $this->postJson('/api/v1/auth/social/google/callback', ['code' => 'abc'])->assertOk()->assertJsonPath('data.person.email_verified', true);
        $this->postJson('/api/v1/admin/auth/social/google/callback', ['code' => 'abc'])->assertStatus(401);
        $this->assertSame(0, Admin::query()->count());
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
        $session = $this->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password'])->json('data');
        $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile');

        // Signed in: token by primary key + its user; last_used_at was written moments ago, so no write.
        $this->assertSame(2, $this->countQueries(fn () => $this->resetAuth()->withToken($session['access_token'])->getJson('/api/v1/auth/my-profile')->assertOk()));
        // Login: the user by one indexed column + the two token INSERTs.
        $this->assertSame(3, $this->countQueries(fn () => $this->resetAuth()->postJson('/api/v1/auth/login', ['email_or_phone' => $user->email, 'password' => 'password'])->assertOk()));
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
        $provider->shouldReceive('user')->andReturn((new SocialUser)->setRaw(['email_verified' => true])->map(['name' => 'New Person', 'email' => $email]));
        Socialite::shouldReceive('buildProvider')->andReturn($provider);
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
