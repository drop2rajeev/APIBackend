<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use App\Handlers\NotifyHandler;
use App\Models\Admin;
use App\Models\ApplicationLog;
use App\Models\Business;
use App\Models\Client;
use App\Models\Employee;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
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

    /** Wrong passwords per account (any IP) before sign-in locks for LOGIN_LOCK_SECONDS; Google / GitHub and forgot-password stay open, so a lock never shuts the owner out. */
    private const MAX_FAILED_LOGINS = 4;

    private const LOGIN_LOCK_SECONDS = 300;

    private const SOCIAL_STATE_MINUTES = 10;

    /** Emails (reset link, verify link) per address: the next one only after EMAIL_GAP_SECONDS; EMAIL_MAX_SENDS within EMAIL_LOCK_SECONDS lock it for EMAIL_LOCK_SECONDS. */
    private const EMAIL_GAP_SECONDS = 30;

    private const EMAIL_MAX_SENDS = 3;

    private const EMAIL_LOCK_SECONDS = 300;

    /**
     * @return array{person: Admin|User, tokens: array}
     *
     * @throws ApiException 401 on any wrong detail (never says which), 403 email not verified yet (a new link is sent), 429 locked (with Retry-After)
     */
    public function login(string $audience, string $email, string $password, array $device): array
    {
        // Counted for every email, with or without an account, so the lock itself never reveals one.
        $failureKey = $this->loginFailureKey($audience, $email);

        $signIn = ['email' => $email, 'method' => 'password'];

        if (RateLimiter::tooManyAttempts("{$failureKey}:lock", 1)) {
            $this->auditSignIn($audience, 'failed', null, [...$signIn, 'reason' => 'locked']);
            $this->throwLoginLocked(RateLimiter::availableIn("{$failureKey}:lock"));
        }

        $person = $this->findUser($audience, $email);

        if ($person === null || $person->password === null) {
            $this->spendHashTime($password);
            $this->auditSignIn($audience, 'failed', $person, [...$signIn, 'reason' => $person === null ? 'unknown_email' : 'no_password']);
            $this->failLogin($failureKey);
        }

        if (! Hash::check($password, $person->password) || ! $this->maySignIn($person)) {
            $this->auditSignIn($audience, 'failed', $person, [...$signIn, 'reason' => $this->maySignIn($person) ? 'wrong_password' : 'inactive']);
            $this->failLogin($failureKey);
        }

        RateLimiter::clear($failureKey);

        // Only after the right password, so it never tells a stranger the account exists.
        if ($person->email_verified_at === null) {
            $this->auditSignIn($audience, 'failed', $person, [...$signIn, 'reason' => 'email_not_verified']);
            $this->limitEmails('verify-email', $audience, $email, 'Please verify your email first. We have sent a link to it');
            $this->sendVerifyEmail($person);

            throw new ApiException('Please verify your email first. We have sent a link to it.', 403);
        }

        $this->auditSignIn($audience, 'signed_in', $person, $signIn);

        return $this->startSession($person, $device, clientId: $this->defaultWorkplace($person));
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
                    .'<p>Someone tried to create a new account with this email. You already have one: '
                    .'<a href="'.e($this->frontendUrl('user').'/login').'">sign in</a>, or reset your password if you forgot it.</p>'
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
            // Counts as the first link, so a sign-in right after cannot send a second at once.
            $this->limitEmails('verify-email', 'user', $user->email);
            $this->sendVerifyEmail($user);
        });
    }

    /** @return list<string> */
    public function socialProviders(): array
    {
        return array_values(array_filter(array_keys(self::SOCIAL_PROVIDERS), $this->isSocialAvailable(...)));
    }

    /**
     * The frontend keeps the state (sessionStorage) and must find the same value on its callback page before posting the code: that check is what stops login CSRF.
     *
     * @return array{url: string, state: string}
     *
     * @throws ApiException 404 when the provider is switched off or not configured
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
     * @throws ApiException 401 when the code fails or no account may be used
     */
    public function socialLogin(string $audience, string $provider, string $state, array $device): array
    {
        $socialProvider = $this->socialProvider($audience, $provider);
        $this->checkSocialState($audience, $provider, $state);

        try {
            $socialUser = $socialProvider->user();
        } catch (Throwable) {
            $this->auditSignIn($audience, 'failed', null, ['method' => $provider, 'reason' => 'provider_error']);

            throw new ApiException('Sign-in with '.ucfirst($provider).' failed. Please try again.', 401);
        }

        $email = Str::lower(trim((string) $socialUser->getEmail()));
        $signIn = ['email' => $email, 'method' => $provider];

        // Google says whether it checked the email; GitHub only returns a verified primary email.
        $isGoogleUnverified = $provider === 'google' && ! ($socialUser->user['email_verified'] ?? false);

        if ($email === '' || $isGoogleUnverified) {
            $this->auditSignIn($audience, 'failed', null, [...$signIn, 'reason' => 'no_verified_email']);

            throw new ApiException('Your '.ucfirst($provider).' account has no verified email.', 401);
        }

        $person = $this->findUser($audience, $email);

        if ($person === null && $audience === 'user') {
            $name = trim((string) ($socialUser->getName() ?: Str::before($email, '@')));
            // Two sign-ups racing for one email: the loser hits the unique key and takes the winner's row, not a 409.
            $person = User::query()->createOrFirst(['email' => $email], [
                'name' => Str::limit($name, 100, ''),
                'email_verified_at' => now(),
            ]);
        }

        if ($person === null || ! $this->maySignIn($person)) {
            $this->auditSignIn($audience, 'failed', $person, [...$signIn, 'reason' => $person === null ? 'unknown_email' : 'inactive']);

            throw new ApiException('No account can sign in with this email.', 401);
        }

        // The provider proved the email; a password set before that came from whoever registered it, maybe not the owner.
        if ($person->email_verified_at === null) {
            $person->forceFill(['email_verified_at' => now(), ...($person instanceof User ? ['password' => null] : [])])->save();
        }

        $this->auditSignIn($audience, 'signed_in', $person, $signIn);

        return $this->startSession($person, $device, clientId: $this->defaultWorkplace($person));
    }

    /** Swaps both tokens of the sign-in; the old refresh token stops working at once, even for a second request racing this one. */
    public function refresh(Admin|User $person, PersonalAccessToken $refreshToken, array $device): array
    {
        if (! $this->maySignIn($person) || $person->email_verified_at === null) {
            $person->tokens()->delete();

            throw new ApiException(self::INVALID_CREDENTIALS, 401);
        }

        // The device carries over; only fields the app sent again replace it.
        $device = [
            ...$refreshToken->only(self::DEVICE_FIELDS),
            ...array_filter($device, static fn ($value) => $value !== null),
        ];

        return DB::transaction(function () use ($person, $refreshToken, $device): array {
            // Ids up to the refresh token = this pair only, never the pair a racing refresh just made; 0 rows = already used.
            $usedRows = $person->tokens()
                ->where('name', $refreshToken->name)
                ->where($refreshToken->getKeyName(), '<=', $refreshToken->getKey())
                ->delete();

            if ($usedRows === 0) {
                throw new ApiException(self::INVALID_CREDENTIALS, 401);
            }

            // The new pair keeps the workplace, so a refreshed session never drifts to another client.
            return $this->startSession($person, $device, $refreshToken->name, $refreshToken->bound_client_id);
        });
    }

    /** This device only: the access and refresh token of the current sign-in. */
    public function logout(Admin|User $person, PersonalAccessToken $accessToken): void
    {
        $person->tokens()->where('name', $accessToken->name)->delete();
        $this->auditSignIn($this->audienceOf($person), 'signed_out', $person);
    }

    /** Every device of the person, this one included, in one DELETE. */
    public function logoutAll(Admin|User $person): void
    {
        $person->tokens()->delete();
        $this->auditSignIn($this->audienceOf($person), 'signed_out_everywhere', $person);
    }

    /** Same answer and the same request work (one queued job) whether an account matches or not; the lookup and token run on the worker. */
    public function sendResetLink(string $audience, string $email): void
    {
        // Counted per email whether or not an account matches, so the limit reveals nothing.
        $this->limitEmails('reset-password', $audience, $email, 'Please wait before asking for another reset link');
        // No account lookup here (the worker does it), so the row holds only the email typed.
        $this->auditSignIn($audience, 'reset_link_requested', null, ['email' => $email]);

        // Encrypted: the jobs table must not hold who asked.
        $sealed = Crypt::encrypt([$audience, $email]);
        dispatch(static fn () => app(self::class)->deliverResetLink(...Crypt::decrypt($sealed)))->onQueue(NotifyHandler::QUEUE);
    }

    /** Runs on the worker; sendResetLink() already limited how often. Public because the queued closure calls it. */
    public function deliverResetLink(string $audience, string $email): void
    {
        $person = $this->findUser($audience, $email);
        $tokens = $this->passwordBroker($audience)->getRepository();

        if ($person === null) {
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

    /** @throws ApiException 422 when the link is wrong or expired */
    public function resetPassword(string $audience, array $data): void
    {
        $status = $this->passwordBroker($audience)->reset(
            [
                'email' => $data['email'],
                'token' => $data['token'],
                'password' => $data['password'],
            ],
            function (Admin|User $person, string $password) use ($audience): void {
                $person->forceFill(['password' => $password])->save();
                // A new password signs every device out and lifts the wrong-password lock, as its message promises.
                $person->tokens()->delete();
                $failureKey = $this->loginFailureKey($audience, $person->email);
                RateLimiter::clear($failureKey);
                RateLimiter::clear("{$failureKey}:lock");
                $this->auditSignIn($audience, 'password_reset', $person);
            },
        );

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw new ApiException('This reset link is invalid or has expired.', 422);
        }
    }

    /** @throws ApiException 404 unknown account, 403 the link was not made for this email */
    public function verifyEmail(string $audience, int $id, string $hash): void
    {
        $person = $this->personQuery($audience)->find($id)
            ?? throw new ApiException('Account not found.', 404);

        if (! hash_equals(sha1($person->email), $hash)) {
            throw new ApiException('This verification link is not valid.', 403);
        }

        if (! $person->hasVerifiedEmail()) {
            $person->markEmailAsVerified();
            $this->auditSignIn($audience, 'email_verified', $person);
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

    /** Every account the person works in, with their businesses there; only their own places, never anyone else's staff. */
    public function workplaces(User $person, ?int $currentClientId): array
    {
        $jobRows = $this->activeEmployeeRows($person);
        $clientIds = $this->workplaceClientIds($person);
        if ($clientIds === []) {
            return [];
        }

        $owners = Client::query()
            ->with('owner:user_id,name')
            ->whereIn('client_id', $clientIds)
            ->get(['client_id', 'user_id'])
            ->keyBy('client_id');

        $ownClient = $owners->firstWhere('user_id', $person->user_id);
        $ownBusinesses = $ownClient === null ? collect() : Business::query()
            ->where('client_id', $ownClient->client_id)
            ->orderBy('business_id')
            ->get(['business_id', 'name']);

        $jobs = $jobRows
            ->load(['business:business_id,name', 'department:department_id,name'])
            ->groupBy('client_id');

        return collect($clientIds)->map(function (int $clientId) use ($owners, $ownClient, $ownBusinesses, $jobs, $currentClientId): array {
            $isOwner = $ownClient?->client_id === $clientId;

            $businesses = $isOwner
                ? $ownBusinesses->map(static fn (Business $business): array => [
                    'business_id' => $business->business_id,
                    'name' => $business->name,
                    'role' => 'owner',
                    'department_name' => null,
                ])
                : $jobs->get($clientId, collect())->map(static fn (Employee $job): array => [
                    'business_id' => $job->business_id,
                    'name' => $job->business?->name,
                    'role' => $job->role,
                    'department_name' => $job->department?->name,
                ]);

            return [
                'client_id' => $clientId,
                'owner_name' => $owners->get($clientId)?->owner?->name,
                'is_owner' => $isOwner,
                'is_current' => $clientId === $currentClientId,
                'businesses' => $businesses->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Ties this sign-in to another workplace without a password: a new token pair for the chosen client, the old pair deleted.
     * A null client starts setup (onboarding of one's own business).
     *
     * @throws ApiException 403 when the person does not work in that client
     */
    public function switchWorkplace(User $person, PersonalAccessToken $currentToken, ?int $clientId): array
    {
        if ($clientId !== null && $this->permissionHandler->forClient($person, $clientId) === []) {
            throw new ApiException('You do not work in this account.', 403);
        }

        $device = $currentToken->only(self::DEVICE_FIELDS);

        return DB::transaction(function () use ($person, $currentToken, $device, $clientId): array {
            $person->tokens()->where('name', $currentToken->name)->delete();

            return $this->startSession($person, $device, clientId: $clientId);
        });
    }

    /** Moves this sign-in (access + refresh token) to the client it just created; no new tokens, so the app keeps working. */
    public function bindSession(PersonalAccessToken $currentToken, int $clientId): void
    {
        if ($currentToken->bound_client_id === $clientId) {
            return;
        }

        $this->applyFilters(PersonalAccessToken::query(), [
            'tokenable_type' => $currentToken->tokenable_type,
            'tokenable_id' => $currentToken->tokenable_id,
            'name' => $currentToken->name,
        ])->update(['bound_client_id' => $clientId]);

        // The rest of this request already works in the new account.
        $currentToken->bound_client_id = $clientId;
        $currentToken->syncOriginalAttribute('bound_client_id');
    }

    /** Ends every sign-in of the user in that client (all of them when null): removed or disabled staff are out at once. */
    public function revokeTokens(int $userId, ?int $clientId = null): void
    {
        $conditions = [
            'tokenable_type' => (new User)->getMorphClass(),
            'tokenable_id' => $userId,
        ];
        if ($clientId !== null) {
            $conditions['bound_client_id'] = $clientId;
        }

        $this->applyFilters(PersonalAccessToken::query(), $conditions)->delete();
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
    private function startSession(Admin|User $person, array $device, ?string $sessionId = null, ?int $clientId = null): array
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
            $clientId,
        );

        return [
            'person' => $person,
            'tokens' => [
                'token_type' => 'Bearer',
                'access_token' => $tokens['access'],
                'expires_in' => self::ACCESS_MINUTES * 60,
                'refresh_token' => $tokens['refresh'],
                'refresh_expires_in' => $refreshMinutes * 60,
                'client_id' => $clientId,
            ],
        ];
    }

    /** Exactly one workplace opens at sign-in; with none or several the app asks first. */
    private function defaultWorkplace(Admin|User $person): ?int
    {
        if (! $person instanceof User) {
            return null;
        }

        $clientIds = $this->workplaceClientIds($person);

        return count($clientIds) === 1 ? $clientIds[0] : null;
    }

    /** @return list<int> the own client and every client the person is active staff in, in one UNION query */
    private function workplaceClientIds(User $person): array
    {
        $ownClient = $this->applyFilters(Client::query()->select('client_id'), ['user_id' => $person->user_id]);
        $staffClients = $this->applyFilters(Employee::query()->select('client_id'), [
            'user_id' => $person->user_id,
            'status' => 'active',
        ]);

        return $ownClient->union($staffClients)->pluck('client_id')->map(intval(...))->all();
    }

    private function activeEmployeeRows(User $person): EloquentCollection
    {
        return $this->applyFilters(Employee::query(), [
            'user_id' => $person->user_id,
            'status' => 'active',
        ])
            ->orderBy('employee_id')
            ->get(['employee_id', 'client_id', 'business_id', 'role', 'department_id']);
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
    private function createSessionTokens(Admin|User $person, string $sessionId, array $device, int $refreshMinutes, ?int $clientId): array
    {
        $audience = $this->audienceOf($person);
        $create = static function (string $ability, int $minutes) use ($person, $sessionId, $device, $clientId): string {
            // Same format as Sanctum's createToken(), plus the device columns in the one INSERT.
            $entropy = Str::random(40);
            $plain = config('sanctum.token_prefix', '').$entropy.hash('crc32b', $entropy);
            /** @var PersonalAccessToken $token */
            $token = $person->tokens()->create([
                ...array_intersect_key($device, array_flip(self::DEVICE_FIELDS)),
                'name' => $sessionId,
                'token' => hash('sha256', $plain),
                'abilities' => [$ability],
                'bound_client_id' => $clientId,
                // Signing in is a use: the token's first request then skips the last_used_at write.
                'last_used_at' => now(),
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

    /**
     * Reserves one email send for this address or refuses with 429 + Retry-After; never touches the DB.
     *
     * @throws ApiException 429 within EMAIL_GAP_SECONDS of the last send, or while locked after EMAIL_MAX_SENDS
     */
    public function limitEmails(string $purpose, string $audience, string $email, string $message = 'Please wait'): void
    {
        $key = "email-limit:{$purpose}:{$audience}:".sha1($email);

        foreach (["{$key}:lock", "{$key}:gap"] as $waitKey) {
            if (RateLimiter::tooManyAttempts($waitKey, 1)) {
                $seconds = max(1, RateLimiter::availableIn($waitKey));

                throw new ApiException("{$message}. Try again in ".waitText($seconds).'.', 429, ['Retry-After' => $seconds]);
            }
        }

        RateLimiter::hit("{$key}:gap", self::EMAIL_GAP_SECONDS);

        if (RateLimiter::hit("{$key}:sends", self::EMAIL_LOCK_SECONDS) >= self::EMAIL_MAX_SENDS) {
            RateLimiter::clear("{$key}:sends");
            RateLimiter::hit("{$key}:lock", self::EMAIL_LOCK_SECONDS);
        }
    }

    /**
     * Counts one wrong try (same for every email, so it reveals no account) and tells how many are left, as banks do.
     *
     * @throws ApiException 401 with the tries left, or 429 once the last one is used
     */
    private function failLogin(string $failureKey): never
    {
        $triesLeft = self::MAX_FAILED_LOGINS - RateLimiter::hit($failureKey, self::LOGIN_LOCK_SECONDS);

        if ($triesLeft <= 0) {
            RateLimiter::clear($failureKey);
            RateLimiter::hit("{$failureKey}:lock", self::LOGIN_LOCK_SECONDS);
            $this->throwLoginLocked(self::LOGIN_LOCK_SECONDS);
        }

        $tries = $triesLeft === 1 ? '1 attempt' : "{$triesLeft} attempts";
        $minutes = intdiv(self::LOGIN_LOCK_SECONDS, 60);

        throw new ApiException(self::INVALID_CREDENTIALS." {$tries} left before sign-in is locked for {$minutes} minutes.", 401);
    }

    /** @throws ApiException 429 with Retry-After */
    private function throwLoginLocked(int $seconds): never
    {
        $seconds = max(1, $seconds);

        throw new ApiException(
            'Too many wrong attempts. Sign-in is locked; try again in '.waitText($seconds).', or reset your password.',
            429,
            ['Retry-After' => $seconds],
        );
    }

    /** Admin sign-in events go to the audit log; a user's sign-in writes nothing extra. */
    private function auditSignIn(string $audience, string $action, Admin|User|null $person, array $values = []): void
    {
        if ($audience === 'admin') {
            ApplicationLog::recordSignIn($action, $person instanceof Admin ? $person : null, $values);
        }
    }

    private function loginFailureKey(string $audience, string $email): string
    {
        return "login-failures:{$audience}:".sha1($email);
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

    /** Enabled and configured: the sign-in page shows only these buttons. */
    private function isSocialAvailable(string $provider): bool
    {
        $config = config("services.socialite.{$provider}");

        return isset(self::SOCIAL_PROVIDERS[$provider])
            && ! empty($config['enabled'])
            && ! empty($config['client_id'])
            && ! empty($config['client_secret']);
    }

    /** @throws ApiException 404 */
    private function socialProvider(string $audience, string $provider): AbstractProvider
    {
        if (! $this->isSocialAvailable($provider)) {
            throw new ApiException('This sign-in method is not available.', 404);
        }

        $redirectUrl = $this->frontendUrl($audience)."/auth/{$provider}/callback";

        return Socialite::buildProvider(self::SOCIAL_PROVIDERS[$provider], [...config("services.socialite.{$provider}"), 'redirect' => $redirectUrl])
            ->stateless();
    }

    /** @throws ApiException 401 when the state is not one this API issued for this portal and provider in the last few minutes, or was used already */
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

        // Single use: the first callback claims the nonce until the state expires, so a replayed state is refused.
        $isFirstUse = $isValid && Cache::add(
            'social-state:'.sha1((string) ($issued['nonce'] ?? '')),
            true,
            $issued['expires_at'] - now()->getTimestamp() + 1,
        );

        if (! $isFirstUse) {
            throw new ApiException('This sign-in has expired. Please start again.', 401);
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
