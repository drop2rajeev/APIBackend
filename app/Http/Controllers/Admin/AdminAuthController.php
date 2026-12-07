<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\ApplicationLog;
use Exception;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\GoogleProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose Super admin panel login (password or enabled social provider), logout, email verification, forgot and reset password on the session guard "admin"; no registration.
 */
final class AdminAuthController extends Controller
{
    /** One answer for unknown email, wrong password or wrong code, so the panel never reveals which admin emails exist. */
    private const string NO_MATCH = 'These details do not match an active admin account.';

    /** Hash of a random throw-away password, checked for unknown emails so both paths cost the same time. */
    private const string DUMMY_HASH = '$2y$12$hWm7DAybzEaNwo1EgS1hdus.HwP8fQ/knQPNKAKC9aCAbwEraZIWO';

    private const string INACTIVE = 'Your admin account is inactive. Please contact the main administrator.';

    /** Failed sign-ins allowed per email from one IP, and per email from all IPs (guessing spread over many IPs), before a LOCK_SECONDS pause. */
    private const int MAX_ATTEMPTS = 5;

    private const int MAX_ATTEMPTS_ALL_IPS = 20;

    private const int LOCK_SECONDS = 900;

    /** Validity of a password reset code. */
    private const int RESET_MINUTES = 15;

    /** Social providers the panel supports; each shows only when enabled in the LOGIN system config and fully configured. */
    private const array SOCIAL_PROVIDERS = ['google' => GoogleProvider::class, 'github' => GithubProvider::class];

    /** Ways an admin sign-in code can be sent, in the order they are offered. */
    private const array OTP_CHANNELS = ['email', 'sms'];

    public function showLogin(): View
    {
        return view('admin.login', [
            'socialProviders' => array_values(array_filter(array_keys(self::SOCIAL_PROVIDERS), $this->socialEnabled(...))),
            'otpLogin' => $this->otpLoginChannels() !== [],
        ]);
    }

    public function showOtpRequest(): View
    {
        abort_unless($this->otpLoginChannels() !== [], 404);

        return view('admin.otp-request', ['channels' => $this->otpLoginChannels()]);
    }

    /** @throws ValidationException 422: locked email, unknown / inactive account, channel not available, or asked again within 30 seconds */
    public function sendOtp(Request $request): RedirectResponse
    {
        abort_unless($this->otpLoginChannels() !== [], 404);
        $data = $request->validate(['email' => ['required', 'email', 'max:150'], 'channel' => ['required', 'in:' . implode(',', $this->otpLoginChannels())]]);
        $email = Admin::lower($data['email']);

        $this->assertNotLocked($email);
        $admin = Admin::query()->where('email', $email)->first();
        $request->session()->put('admin_otp', ['email' => $email, 'channel' => $data['channel']]);

        // Unknown, inactive or no mobile: the same "code sent" answer as a real send, and nothing is sent.
        if (! $admin instanceof Admin || ! $admin->is_active || ($data['channel'] === 'sms' && blank($admin->phone))) {
            $this->hitLock($email);
            ApplicationLog::record('admin_auth', 'login_failed', $admin?->admin_id, ['email' => $email, 'method' => 'otp', 'reason' => $admin ? ($admin->is_active ? 'no_phone' : 'inactive') : 'no_account'], $admin?->admin_id);

            return redirect()->route('admin.login.otp.verify')->with('status', $this->otpSentMessage());
        }

        return $this->sendLoginOtp($admin, $data['channel']);
    }

    public function showOtpVerify(Request $request): View|RedirectResponse
    {
        $pending = $request->session()->get('admin_otp');

        if ($pending === null) {
            return redirect()->route('admin.login.otp');
        }

        $admin = Admin::query()->where('email', $pending['email'])->where('is_active', true)->first();
        $phone = $admin instanceof Admin ? (string) $admin->phone : '';

        return view('admin.otp-verify', [
            'destination' => $pending['channel'] === 'sms' ? ($phone === '' ? 'your mobile' : $this->mask($phone)) : $this->mask($pending['email']),
            'channel' => $pending['channel'],
            'resendIn' => $this->otpHandler->secondsUntilNextOtp($pending['email'], $this->otpHandler::TYPE_ADMIN_LOGIN),
        ]);
    }

    public function resendOtp(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('admin_otp');
        $admin = $pending ? Admin::query()->where('email', $pending['email'])->where('is_active', true)->first() : null;

        if ($pending === null) {
            return redirect()->route('admin.login.otp');
        }

        return $admin instanceof Admin ? $this->sendLoginOtp($admin, $pending['channel']) : redirect()->route('admin.login.otp.verify')->with('status', $this->otpSentMessage());
    }

    /** @throws ValidationException 422: locked email, wrong / expired code, or too many wrong codes */
    public function verifyOtp(Request $request): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:10']])['code'];
        $pending = $request->session()->get('admin_otp');
        $admin = $pending ? Admin::query()->where('email', $pending['email'])->where('is_active', true)->first() : null;

        if ($pending === null) {
            return redirect()->route('admin.login.otp');
        }

        $this->assertNotLocked($pending['email'], 'code');

        if (! $admin instanceof Admin) {
            $this->hitLock($pending['email']);
            throw ValidationException::withMessages(['code' => 'This code is wrong or has expired.']);
        }

        try {
            $valid = $this->otpHandler->verify($admin->email, $this->otpHandler::TYPE_ADMIN_LOGIN, $code);
        } catch (Exception $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        if (! $valid) {
            $this->hitLock($admin->email);
            ApplicationLog::record('admin_auth', 'login_failed', $admin->admin_id, ['method' => 'otp', 'reason' => 'wrong_code'], $admin->admin_id);
            throw ValidationException::withMessages(['code' => 'This code is wrong or has expired.']);
        }

        $this->clearLock($admin->email);
        $request->session()->forget('admin_otp');
        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();
        ApplicationLog::record('admin_auth', 'login', $admin->admin_id, ['method' => 'otp_' . $pending['channel']]);

        return redirect()->intended(route('admin.dashboard'));
    }

    /** Off or unknown provider is a 404, so a disabled login cannot be reached by URL either. */
    public function socialRedirect(string $provider): SymfonyRedirect
    {
        return $this->socialProvider($provider)->redirect();
    }

    /** Social login only signs in an existing admin with the same email; it never creates one. */
    public function socialCallback(string $provider): RedirectResponse
    {
        try {
            $socialUser = $this->socialProvider($provider)->user();
            // Google can return an address it has not verified; only a verified one may match an admin (GitHub returns the verified primary).
            $email = $provider === 'google' && ($socialUser->user['email_verified'] ?? false) !== true ? '' : Admin::lower((string) $socialUser->getEmail());
        } catch (Throwable) {
            return redirect()->route('admin.login')->withErrors(['email' => 'Could not sign in with ' . ucfirst($provider) . '. Please try again.']);
        }

        $admin = $email === '' ? null : Admin::query()->where('email', $email)->first();

        if (! $admin instanceof Admin || ! $admin->is_active) {
            ApplicationLog::record('admin_auth', 'login_failed', $admin?->admin_id, ['email' => $email, 'method' => $provider, 'reason' => $admin ? 'inactive' : 'no_account'], $admin?->admin_id);

            return redirect()->route('admin.login')->withErrors(['email' => $email === ''
                ? 'Your ' . ucfirst($provider) . ' account did not share a verified email address.'
                : 'This ' . ucfirst($provider) . ' account is not linked to an active admin.']);
        }

        Auth::guard('admin')->login($admin);
        request()->session()->regenerate();
        ApplicationLog::record('admin_auth', 'login', $admin->admin_id, ['method' => $provider]);

        return redirect()->intended(route('admin.dashboard'));
    }

    /** @throws ValidationException 422: unknown email, wrong password, or inactive account (each with its own message) */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $email = Admin::lower($credentials['email']);
        $this->assertNotLocked($email);

        $admin = Admin::query()->where('email', $email)->first();

        // Hash checked even for an unknown email, so the response time does not reveal whether the admin exists.
        $passwordOk = Hash::check($credentials['password'], $admin?->password ?? self::DUMMY_HASH);

        if (! $admin instanceof Admin || ! $passwordOk) {
            $this->hitLock($email);
            ApplicationLog::record('admin_auth', 'login_failed', $admin?->admin_id, ['email' => $email, 'method' => 'password', 'reason' => $admin ? 'wrong_password' : 'no_account'], $admin?->admin_id);
            throw ValidationException::withMessages(['email' => self::NO_MATCH]);
        }

        // Checked after the password, so the account status is revealed only to someone who knows it.
        if (! $admin->is_active) {
            ApplicationLog::record('admin_auth', 'login_failed', $admin->admin_id, ['method' => 'password', 'reason' => 'inactive'], $admin->admin_id);
            throw ValidationException::withMessages(['email' => self::INACTIVE]);
        }

        $this->clearLock($email);
        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();
        ApplicationLog::record('admin_auth', 'login', $admin->admin_id, ['method' => 'password']);

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        ApplicationLog::record('admin_auth', 'logout', auth('admin')->id());
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('status', 'You have been logged out.');
    }

    public function showForgotPassword(): View
    {
        return view('admin.forgot-password');
    }

    /** Same answer whether or not the email belongs to an active admin; a code goes out only when it does, and a send error (e.g. asked again too soon) is never shown, as it would prove the admin exists. */
    public function sendResetCode(Request $request): RedirectResponse
    {
        $email = Admin::lower($request->validate(['email' => ['required', 'email', 'max:150']])['email']);
        $admin = Admin::query()->where('email', $email)->where('is_active', true)->first();
        $request->session()->put('admin_reset', $email);

        if ($admin instanceof Admin) {
            try {
                $otp = $this->otpHandler->generate($email, $this->otpHandler::TYPE_ADMIN_RESET_PASSWORD, expiryMinutes: self::RESET_MINUTES)['code'];
                $app = config('app.name');
                $this->notificationHandler->notifyEmail("Your {$app} password reset code", $email, "{$otp} is your {$app} admin password reset code. It expires in " . self::RESET_MINUTES . ' minutes. If you did not ask for it, ignore this email.', emailType: 'text/plain', event: 'admin_reset_otp', secret: $otp);
                ApplicationLog::record('admin_auth', 'reset_code_sent', $admin->admin_id, null, $admin->admin_id);
            } catch (Exception $e) {
                ApplicationLog::record('admin_auth', 'reset_code_failed', $admin->admin_id, ['reason' => $e->getMessage()], $admin->admin_id);
            }
        }

        return redirect()->route('admin.password.reset')->with('status', "If {$email} belongs to an active admin, a code has been sent. It is valid for " . self::RESET_MINUTES . ' minutes.');
    }

    public function showResetPassword(Request $request): View|RedirectResponse
    {
        $email = $request->session()->get('admin_reset');

        return $email === null ? redirect()->route('admin.password.request') : view('admin.reset-password', ['email' => $email]);
    }

    /** @throws ValidationException 422: wrong / expired code, too many wrong codes (shared sign-in lock), or a weak new password */
    public function resetPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()->symbols()],
        ]);
        $email = $request->session()->get('admin_reset');

        if ($email === null) {
            return redirect()->route('admin.password.request');
        }

        $this->assertNotLocked($email, 'code');
        $admin = Admin::query()->where('email', $email)->where('is_active', true)->first();

        try {
            $valid = $admin instanceof Admin && $this->otpHandler->verify($email, $this->otpHandler::TYPE_ADMIN_RESET_PASSWORD, $data['code']);
        } catch (Exception $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        if (! $valid) {
            $this->hitLock($email);
            throw ValidationException::withMessages(['code' => 'This code is wrong or has expired.']);
        }

        $this->clearLock($email);
        $request->session()->forget('admin_reset');
        $admin->forceFill(['password' => $data['password']])->save();
        $admin->endSessions();
        ApplicationLog::record('admin_auth', 'password_reset', $admin->admin_id, null, $admin->admin_id);

        return redirect()->route('admin.login')->with('status', 'Your password has been reset and every other session signed out. Please log in with the new password.');
    }

    public function showConfirmPassword(): View
    {
        return view('admin.confirm-password');
    }

    /** @throws ValidationException 422 on a wrong password; five misses in a minute are throttled by the route */
    public function confirmPassword(Request $request): RedirectResponse
    {
        $admin = $request->user('admin');

        if (! Hash::check((string) $request->validate(['password' => ['required', 'string', 'max:255']])['password'], $admin->password)) {
            ApplicationLog::record('admin_auth', 'confirm_failed', $admin->admin_id);
            throw ValidationException::withMessages(['password' => 'The password you entered is incorrect.']);
        }

        $request->session()->put('admin.password_confirmed_at', time());
        ApplicationLog::record('admin_auth', 'password_confirmed', $admin->admin_id);

        return redirect()->intended(route('admin.dashboard'))->with('status', 'Password confirmed. Repeat the action you started.');
    }

    public function showVerifyNotice(Request $request): View|RedirectResponse
    {
        return $request->user()->hasVerifiedEmail() ? redirect()->route('admin.dashboard') : view('admin.verify-email');
    }

    /** Signed link from the email; the request checks the id and email hash belong to the logged-in admin. */
    public function verifyEmail(EmailVerificationRequest $request): RedirectResponse
    {
        $request->fulfill();
        ApplicationLog::record('admin_auth', 'email_verified', $request->user()->admin_id);

        return redirect()->route('admin.dashboard')->with('status', 'Your email address is verified. Welcome to the control centre.');
    }

    public function resendVerification(Request $request): RedirectResponse
    {
        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', "A new verification link has been sent to {$request->user()->email}. It is valid for 60 minutes.");
    }

    /** Password and OTP sign-in share two counters: email + IP (locks one attacker fast) and email alone (a looser cap, so a stranger cannot lock a real admin out). */
    private function lockKeys(string $email): array
    {
        return ['admin-login:' . sha1($email . '|' . request()->ip()) => self::MAX_ATTEMPTS, 'admin-login:' . sha1($email) => self::MAX_ATTEMPTS_ALL_IPS];
    }

    private function hitLock(string $email): void
    {
        foreach (array_keys($this->lockKeys($email)) as $key) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
        }
    }

    private function clearLock(string $email): void
    {
        foreach (array_keys($this->lockKeys($email)) as $key) {
            RateLimiter::clear($key);
        }
    }

    /** @throws ValidationException 422 while the email is locked */
    private function assertNotLocked(string $email, string $field = 'email'): void
    {
        foreach ($this->lockKeys($email) as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                ApplicationLog::record('admin_auth', 'login_locked', null, ['email' => $email]);
                throw ValidationException::withMessages([$field => 'Too many failed sign-ins. Try again in ' . max(1, (int) ceil(RateLimiter::availableIn($key) / 60)) . ' minute(s).']);
            }
        }
    }

    private function otpSentMessage(): string
    {
        return 'If this matches an active admin, a ' . $this->otpHandler::DEFAULT_LENGTH . '-digit code has been sent. It is valid for ' . $this->otpHandler::EXPIRY_MINUTES . ' minutes.';
    }

    /** Sign-in OTP channels switched on in LOGIN.otp.admin, email first (MySQL JSON reorders keys); SMS only once its provider is ready. */
    private function otpLoginChannels(): array
    {
        $on = (array) $this->systemConfig->setting('LOGIN', 'otp.admin', []);

        return array_values(array_filter(self::OTP_CHANNELS, fn (string $channel): bool => ! empty($on[$channel]) && ($channel === 'email' || $this->smsHandler->isReady())));
    }

    /** OtpHandler makes the code (rate limits included); this method words it; NotificationHandler sends it with the code masked in its log. */
    private function sendLoginOtp(Admin $admin, string $channel): RedirectResponse
    {
        try {
            $otp = $this->otpHandler->generate($admin->email, $this->otpHandler::TYPE_ADMIN_LOGIN)['code'];
        } catch (Exception $e) {
            return redirect()->route('admin.login.otp.verify')->withErrors(['code' => $e->getMessage()]);
        }

        $app = config('app.name');
        $text = "{$otp} is your {$app} admin sign-in code. It expires in " . $this->otpHandler::EXPIRY_MINUTES . ' minutes. Never share it with anyone.';

        if ($channel === 'sms') {
            $this->notificationHandler->notifySms((string) $admin->phone, $text, event: 'admin_login_otp', secret: $otp);
        } else {
            $this->notificationHandler->notifyEmail("Your {$app} sign-in code", $admin->email, $text, emailType: 'text/plain', event: 'admin_login_otp', secret: $otp);
        }

        ApplicationLog::record('admin_auth', 'otp_sent', $admin->admin_id, ['channel' => $channel], $admin->admin_id);

        return redirect()->route('admin.login.otp.verify')->with('status', $this->otpSentMessage());
    }

    /** ra•••@example.com / •••••3210: enough to recognise, not to harvest. */
    private function mask(string $value): string
    {
        return str_contains($value, '@')
            ? mb_substr($value, 0, 2) . '•••' . mb_substr($value, (int) mb_strpos($value, '@'))
            : str_repeat('•', max(0, mb_strlen($value) - 4)) . mb_substr($value, -4);
    }

    private function socialProvider(string $provider): AbstractProvider
    {
        abort_unless(isset(self::SOCIAL_PROVIDERS[$provider]) && $this->socialEnabled($provider), 404);

        // Public id from the LOGIN system config, secret from env; the panel has its own callback URL.
        return Socialite::buildProvider(self::SOCIAL_PROVIDERS[$provider], [
            'client_id' => $this->systemConfig->setting('LOGIN', "{$provider}.client_id"),
            'client_secret' => config("services.{$provider}.client_secret"),
            'redirect' => route('admin.social.callback', $provider),
        ]);
    }

    /** Switched on and fully configured; a provider missing its credentials stays hidden instead of failing on click. */
    private function socialEnabled(string $provider): bool
    {
        return (bool) $this->systemConfig->setting('LOGIN', "{$provider}.enabled", false)
            && filled($this->systemConfig->setting('LOGIN', "{$provider}.client_id"))
            && filled(config("services.{$provider}.client_secret"));
    }
}
