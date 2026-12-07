<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Exception;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\GoogleProvider;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Every sign-in flow for admins and users: password, Google / GitHub, tokens, password reset, email verification.
 */
final class AuthService extends BaseService
{
    public const ACCESS_MINUTES = 15;

    public const VERIFY_EMAIL_MINUTES = 60;

    public const SOCIAL_PROVIDERS = [
        'google' => GoogleProvider::class,
        'github' => GithubProvider::class,
    ];

    private const DEVICE_FIELDS = ['device_id', 'device_type', 'device_name', 'push_token'];

    /** Checked when no account matches, so a wrong login takes as long as a wrong password (no account probing by timing). */
    private const DUMMY_HASH = '$2y$12$m624MqEBc860UvODqFyl1edVgFXfMIQnml6ijSvBAly813rcpcd6i';

    private const INVALID_CREDENTIALS = 'Invalid sign-in details.';

    /**
     * @return array{person: Admin|User, tokens: array}
     *
     * @throws Exception 401 on any wrong detail (never says which), 403 email not verified yet (a new link is sent)
     */
    public function login(string $audience, string $email, string $password, array $device): array
    {
        $person = $this->findUser($audience, $email);

        if ($person === null || $person->password === null) {
            Hash::check($password, self::DUMMY_HASH);

            throw new Exception(self::INVALID_CREDENTIALS, 401);
        }

        if (! Hash::check($password, $person->password) || ! $this->maySignIn($person)) {
            throw new Exception(self::INVALID_CREDENTIALS, 401);
        }

        // Only after the right password, so it never tells a stranger the account exists.
        if ($person->email_verified_at === null) {
            $this->sendVerifyEmail($person);

            throw new Exception('Please verify your email first. We have sent a new link to it.', 403);
        }

        return $this->startSession($person, $device);
    }

    /** No tokens: the person signs in once the emailed link is opened. */
    public function register(array $data): void
    {
        DB::transaction(function () use ($data): void {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
            ]);
            $this->sendVerifyEmail($user);
        });
    }

    /** @throws Exception 404 when the provider is switched off or not configured */
    public function socialRedirectUrl(string $audience, string $provider): string
    {
        return $this->socialProvider($audience, $provider)->redirect()->getTargetUrl();
    }

    /**
     * The frontend got ?code= back from the provider and posts it here; a client without an account is signed up; an admin never is.
     *
     * @return array{person: Admin|User, tokens: array}
     *
     * @throws Exception 401 when the code fails or no account may be used
     */
    public function socialLogin(string $audience, string $provider, array $device): array
    {
        $socialProvider = $this->socialProvider($audience, $provider);

        try {
            $socialUser = $socialProvider->user();
        } catch (Throwable) {
            throw new Exception('Sign-in with '.ucfirst($provider).' failed. Please try again.', 401);
        }

        $email = Str::lower(trim((string) $socialUser->getEmail()));

        // Google says whether it checked the email; GitHub only returns a verified primary email.
        $isGoogleUnverified = $provider === 'google' && ! ($socialUser->user['email_verified'] ?? false);

        if ($email === '' || $isGoogleUnverified) {
            throw new Exception('Your '.ucfirst($provider).' account has no verified email.', 401);
        }

        $person = $this->findUser($audience, $email);

        if ($person === null && $audience === 'user') {
            $name = trim((string) ($socialUser->getName() ?: Str::before($email, '@')));
            $person = User::query()->create([
                'name' => Str::limit($name, 100, ''),
                'email' => $email,
                'email_verified_at' => now(),
            ]);
        }

        if ($person === null || ! $this->maySignIn($person)) {
            throw new Exception('No account can sign in with this email.', 401);
        }

        // The provider proved the email belongs to them.
        if ($person->email_verified_at === null) {
            $person->forceFill(['email_verified_at' => now()])->save();
        }

        return $this->startSession($person, $device);
    }

    /** Swaps both tokens of the sign-in; the old refresh token stops working at once. */
    public function refresh(Admin|User $person, PersonalAccessToken $refreshToken, array $device): array
    {
        if (! $this->maySignIn($person) || $person->email_verified_at === null) {
            $person->tokens()->delete();

            throw new Exception(self::INVALID_CREDENTIALS, 401);
        }

        // The device carries over; only fields the app sent again replace it.
        $device = [
            ...$refreshToken->only(self::DEVICE_FIELDS),
            ...array_filter($device, static fn ($value) => $value !== null),
        ];

        return DB::transaction(function () use ($person, $refreshToken, $device): array {
            $person->tokens()->where('name', $refreshToken->name)->delete();

            return $this->startSession($person, $device, $refreshToken->name);
        });
    }

    public function logout(Admin|User $person, PersonalAccessToken $accessToken): void
    {
        $person->tokens()->where('name', $accessToken->name)->delete();
    }

    /** Same answer whether an account matches or not; the link always goes to the email, one a minute per account. */
    public function sendResetLink(string $audience, string $email): void
    {
        $person = $this->findUser($audience, $email);
        $tokens = $this->passwordBroker($audience)->getRepository();

        if ($person === null || $tokens->recentlyCreatedToken($person)) {
            return;
        }

        $token = $tokens->create($person);
        $link = $this->frontendUrl($audience).'/reset-password?'.http_build_query([
            'token' => $token,
            'email' => $person->email,
        ]);
        $minutes = (int) config('auth.passwords.'.$this->brokerName($audience).'.expire');

        $this->notifyHandler->notifyEmail(
            subject: 'Reset your password',
            to: $person->email,
            body: '<p>Hello '.e($person->name).',</p>'
                .'<p><a href="'.e($link).'">Reset your password</a>. The link works for '.$minutes.' minutes.</p>'
                .'<p>If you did not ask for this, ignore this email.</p>',
            event: 'reset_password',
            secret: $token,
            person: $person,
        );
    }

    /** @throws Exception 422 when the link is wrong or expired */
    public function resetPassword(string $audience, array $data): void
    {
        $status = $this->passwordBroker($audience)->reset(
            [
                'email' => $data['email'],
                'token' => $data['token'],
                'password' => $data['password'],
            ],
            function (Admin|User $person, string $password): void {
                $person->forceFill(['password' => $password])->save();
                // A new password signs every device out.
                $person->tokens()->delete();
            },
        );

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw new Exception('This reset link is invalid or has expired.', 422);
        }
    }

    /** @throws Exception 404 unknown account, 403 the link was not made for this email */
    public function verifyEmail(string $audience, int $id, string $hash): void
    {
        $person = $this->personQuery($audience)->find($id)
            ?? throw new Exception('Account not found.', 404);

        if (! hash_equals(sha1($person->email), $hash)) {
            throw new Exception('This verification link is not valid.', 403);
        }

        if (! $person->hasVerifiedEmail()) {
            $person->markEmailAsVerified();
        }
    }

    /** The link opens the person's own frontend with the signed API URL, which the frontend calls. */
    public function sendVerifyEmail(Admin|User $person): void
    {
        $audience = $this->audienceOf($person);
        $route = ($audience === 'admin' ? 'admin.' : '').'v1.auth.verify-email';
        $signedUrl = URL::temporarySignedRoute(
            $route,
            now()->addMinutes(self::VERIFY_EMAIL_MINUTES),
            ['id' => $person->getKey(), 'hash' => sha1($person->email)],
        );
        $link = $this->frontendUrl($audience).'/verify-email?'.http_build_query(['url' => $signedUrl]);

        $this->notifyHandler->notifyEmail(
            subject: 'Verify your email',
            to: $person->email,
            body: '<p>Hello '.e($person->name).',</p>'
                .'<p><a href="'.e($link).'">Verify your email</a>. The link works for '.self::VERIFY_EMAIL_MINUTES.' minutes.</p>',
            event: 'verify_email',
            person: $person,
        );
    }

    /** The signed-in person as the frontends see them. */
    public function profile(Admin|User $person): array
    {
        return [
            'id' => $person->getKey(),
            'type' => $this->audienceOf($person),
            'name' => $person->name,
            'email' => $person->email,
            'phone' => $person->phone,
            'email_verified' => $person->email_verified_at !== null,
        ];
    }

    /** @return array{person: Admin|User, tokens: array} */
    private function startSession(Admin|User $person, array $device, ?string $sessionId = null): array
    {
        if ($sessionId === null && ! empty($device['device_id'])) {
            $person->tokens()->where('device_id', $device['device_id'])->delete();
        }

        $refreshMinutes = (int) config('session.lifetime');
        $tokens = $this->createSessionTokens(
            $person,
            $sessionId ?? (string) Str::uuid(),
            $device,
            $refreshMinutes,
        );

        return [
            'person' => $person,
            'tokens' => [
                'token_type' => 'Bearer',
                'access_token' => $tokens['access'],
                'expires_in' => self::ACCESS_MINUTES * 60,
                'refresh_token' => $tokens['refresh'],
                'refresh_expires_in' => $refreshMinutes * 60,
            ],
        ];
    }

    /** One indexed lookup by email (AuthRequest already lowercased it), in the portal's own table. */
    private function findUser(string $audience, string $email): Admin|User|null
    {
        return $this->applyFilters($this->personQuery($audience), ['email' => $email])->first();
    }

    private function personQuery(string $audience): Builder
    {
        return $audience === 'admin' ? Admin::query() : User::query();
    }

    /** @return array{access: string, refresh: string} */
    private function createSessionTokens(Admin|User $person, string $sessionId, array $device, int $refreshMinutes): array
    {
        $audience = $this->audienceOf($person);
        $create = static function (string $ability, int $minutes) use ($person, $sessionId, $device): string {
            // Same format as Sanctum's createToken(), plus the device columns in the one INSERT.
            $entropy = Str::random(40);
            $plain = config('sanctum.token_prefix', '').$entropy.hash('crc32b', $entropy);
            /** @var PersonalAccessToken $token */
            $token = $person->tokens()->create([
                ...array_intersect_key($device, array_flip(self::DEVICE_FIELDS)),
                'name' => $sessionId,
                'token' => hash('sha256', $plain),
                'abilities' => [$ability],
                'expires_at' => now()->addMinutes($minutes),
            ]);

            return $token->getKey().'|'.$plain;
        };

        return [
            'access' => $create($audience, self::ACCESS_MINUTES),
            'refresh' => $create($audience.'-refresh', $refreshMinutes),
        ];
    }

    private function audienceOf(Admin|User $person): string
    {
        return $person instanceof Admin ? 'admin' : 'user';
    }

    private function frontendUrl(string $audience): string
    {
        $portal = $audience === 'admin' ? 'admin' : 'client';

        return rtrim((string) config("app.frontend_url.{$portal}"), '/');
    }

    private function maySignIn(Admin|User $person): bool
    {
        return ! $person instanceof Admin || $person->is_active;
    }

    /** @throws Exception 404 */
    private function socialProvider(string $audience, string $provider): AbstractProvider
    {
        $config = config("services.socialite.{$provider}");

        $isAvailable = isset(self::SOCIAL_PROVIDERS[$provider])
            && ! empty($config['enabled'])
            && ! empty($config['client_id'])
            && ! empty($config['client_secret']);

        if (! $isAvailable) {
            throw new Exception('This sign-in method is not available.', 404);
        }

        $redirectUrl = $this->frontendUrl($audience)."/auth/{$provider}/callback";

        return Socialite::buildProvider(self::SOCIAL_PROVIDERS[$provider], [...$config, 'redirect' => $redirectUrl])
            ->stateless();
    }

    private function passwordBroker(string $audience): PasswordBroker
    {
        return Password::broker($this->brokerName($audience));
    }

    private function brokerName(string $audience): string
    {
        return $audience === 'admin' ? 'admins' : 'users';
    }
}
