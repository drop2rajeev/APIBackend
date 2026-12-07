<?php

declare(strict_types=1);

namespace App\Services;

use App\Handlers\NotifyHandler;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Exception;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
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

    /** Checked when no account matches, so a wrong login takes as long as a wrong password (no account probing by timing); see spendHashTime(). */
    private const DUMMY_HASH = '$2y$12$m624MqEBc860UvODqFyl1edVgFXfMIQnml6ijSvBAly813rcpcd6i';

    private const INVALID_CREDENTIALS = 'Invalid sign-in details.';

    /** Wrong passwords per account (any IP) within LOGIN_LOCK_SECONDS before sign-in waits; Google / GitHub and forgot-password stay open, so a lock never shuts the owner out. */
    private const MAX_FAILED_LOGINS = 10;

    private const LOGIN_LOCK_SECONDS = 900;

    private const SOCIAL_STATE_MINUTES = 10;

    /**
     * @return array{person: Admin|User, tokens: array}
     *
     * @throws Exception 401 on any wrong detail (never says which), 403 email not verified yet (a new link is sent)
     */
    public function login(string $audience, string $email, string $password, array $device): array
    {
        // Counted for every email, with or without an account, so the lock itself never reveals one.
        $failureKey = "login-failures:{$audience}:".sha1($email);

        if (RateLimiter::tooManyAttempts($failureKey, self::MAX_FAILED_LOGINS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($failureKey) / 60);

            throw new Exception("Too many wrong attempts. Try again in {$minutes} minutes, or reset your password.", 429);
        }

        $person = $this->findUser($audience, $email);

        if ($person === null || $person->password === null) {
            $this->spendHashTime($password);
            RateLimiter::hit($failureKey, self::LOGIN_LOCK_SECONDS);

            throw new Exception(self::INVALID_CREDENTIALS, 401);
        }

        if (! Hash::check($password, $person->password) || ! $this->maySignIn($person)) {
            RateLimiter::hit($failureKey, self::LOGIN_LOCK_SECONDS);

            throw new Exception(self::INVALID_CREDENTIALS, 401);
        }

        RateLimiter::clear($failureKey);

        // Only after the right password, so it never tells a stranger the account exists.
        if ($person->email_verified_at === null) {
            $this->sendVerifyEmail($person);

            throw new Exception('Please verify your email first. We have sent a new link to it.', 403);
        }

        return $this->startSession($person, $device);
    }

    /** No tokens: the person signs in once the emailed link is opened. Same answer when the email already has an account: its owner is told instead. */
    public function register(array $data): void
    {
        $existing = $this->findUser('user', $data['email']);

        if ($existing !== null) {
            // Same bcrypt cost as the create below, so the answer time does not reveal the account either.
            Hash::make($data['password']);

            // One notice per address an hour: repeated calls cannot flood the owner's inbox (the answer stays the same).
            if (! RateLimiter::attempt('register-notice:'.sha1($existing->email), 1, static fn (): bool => true, 3600)) {
                return;
            }

            $this->notifyHandler->notifyEmail(
                subject: 'Someone tried to register with your email',
                to: $existing->email,
                body: '<p>Hello '.e($existing->name).',</p>'
                    .'<p>Someone tried to create a new account with this email. You already have one: <a href="'.e($this->frontendUrl('user').'/login').'">sign in</a>, or reset your password if you forgot it.</p>'
                    .'<p>If it was not you, ignore this email.</p>',
                event: 'register_existing_email',
                person: $existing,
            );

            return;
        }

        DB::transaction(function () use ($data): void {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
            $this->sendVerifyEmail($user);
        });
    }

    /**
     * The frontend keeps the state (sessionStorage) and must find the same value on its callback page before posting the code: that check is what stops login CSRF.
     *
     * @return array{url: string, state: string}
     *
     * @throws Exception 404 when the provider is switched off or not configured
     */
    public function socialRedirect(string $audience, string $provider): array
    {
        $state = Crypt::encryptString((string) json_encode([
            'audience' => $audience,
            'provider' => $provider,
            'nonce' => Str::random(32),
            'expires_at' => now()->addMinutes(self::SOCIAL_STATE_MINUTES)->getTimestamp(),
        ]));
        $url = $this->socialProvider($audience, $provider)->with(['state' => $state])->redirect()->getTargetUrl();

        return ['url' => $url, 'state' => $state];
    }

    /**
     * The frontend got ?code= back from the provider and posts it here; a client without an account is signed up; an admin never is.
     *
     * @return array{person: Admin|User, tokens: array}
     *
     * @throws Exception 401 when the code fails or no account may be used
     */
    public function socialLogin(string $audience, string $provider, string $state, array $device): array
    {
        $socialProvider = $this->socialProvider($audience, $provider);
        $this->checkSocialState($audience, $provider, $state);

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

        // The provider proved the email; a password set before that came from whoever registered it, maybe not the owner.
        if ($person->email_verified_at === null) {
            $person->forceFill(['email_verified_at' => now(), ...($person instanceof User ? ['password' => null] : [])])->save();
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

    /** This device only: the access and refresh token of the current sign-in. */
    public function logout(Admin|User $person, PersonalAccessToken $accessToken): void
    {
        $person->tokens()->where('name', $accessToken->name)->delete();
    }

    /** Every device of the person, this one included, in one DELETE. */
    public function logoutAll(Admin|User $person): void
    {
        $person->tokens()->delete();
    }

    /** Same answer and the same request work (one queued job) whether an account matches or not; the lookup and token run on the worker. */
    public function sendResetLink(string $audience, string $email): void
    {
        // Encrypted: the jobs table must not hold who asked.
        $sealed = Crypt::encrypt([$audience, $email]);
        dispatch(static fn () => app(self::class)->deliverResetLink(...Crypt::decrypt($sealed)))->onQueue(NotifyHandler::QUEUE);
    }

    /** Runs on the worker; the link always goes to the email, one a minute per account. Public because the queued closure calls it. */
    public function deliverResetLink(string $audience, string $email): void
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
            queue: false,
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

    /** One bcrypt of the configured cost, like a real password check; if BCRYPT_ROUNDS no longer matches DUMMY_HASH, a fresh hash costs the same. */
    private function spendHashTime(string $password): void
    {
        Hash::needsRehash(self::DUMMY_HASH) ? Hash::make($password) : Hash::check($password, self::DUMMY_HASH);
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

    /** @throws Exception 401 when the state is not one this API issued for this portal and provider in the last few minutes */
    private function checkSocialState(string $audience, string $provider, string $state): void
    {
        try {
            $issued = json_decode(Crypt::decryptString($state), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $issued = null;
        }

        $isValid = is_array($issued)
            && ($issued['audience'] ?? null) === $audience
            && ($issued['provider'] ?? null) === $provider
            && ($issued['expires_at'] ?? 0) >= now()->getTimestamp();

        if (! $isValid) {
            throw new Exception('This sign-in has expired. Please start again.', 401);
        }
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
