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
use Illuminate\Support\Facades\Password;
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
    private const string NO_ACCOUNT = 'No admin account is registered with this email address.';

    private const string INACTIVE = 'Your admin account is inactive. Please contact the main administrator.';

    /** Failed sign-ins allowed per email before it is locked for LOCK_SECONDS, whatever IP they come from. */
    private const int MAX_ATTEMPTS = 5;

    private const int LOCK_SECONDS = 900;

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
        $email = mb_strtolower(trim($data['email']));

        $this->assertNotLocked($email);
        $admin = Admin::query()->where('email', $email)->first();

        if (! $admin instanceof Admin || ! $admin->is_active) {
            RateLimiter::hit($this->lockKey($email), self::LOCK_SECONDS);
            ApplicationLog::record('admin_auth', 'login_failed', $admin?->admin_id, ['email' => $email, 'method' => 'otp', 'reason' => $admin ? 'inactive' : 'no_account'], $admin?->admin_id);
            throw ValidationException::withMessages(['email' => $admin ? self::INACTIVE : self::NO_ACCOUNT]);
        }

        if ($data['channel'] === 'sms' && blank($admin->phone)) {
            throw ValidationException::withMessages(['channel' => 'No mobile number is saved for this account. Choose email instead.']);
        }

        $request->session()->put('admin_otp', ['email' => $email, 'channel' => $data['channel']]);

        return $this->sendLoginOtp($admin, $data['channel']);
    }

    public function showOtpVerify(Request $request): View|RedirectResponse
    {
        $pending = $request->session()->get('admin_otp');
        $admin = $pending ? Admin::query()->where('email', $pending['email'])->first() : null;

        if (! $admin instanceof Admin) {
            return redirect()->route('admin.login.otp');
        }

        return view('admin.otp-verify', [
            'destination' => $this->mask($pending['channel'] === 'sms' ? (string) $admin->phone : $admin->email),
            'channel' => $pending['channel'],
            'resendIn' => $this->otpHandler->secondsUntilNextOtp($admin->email, $this->otpHandler::TYPE_ADMIN_LOGIN),
        ]);
    }

    public function resendOtp(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('admin_otp');
        $admin = $pending ? Admin::query()->where('email', $pending['email'])->where('is_active', true)->first() : null;

        return $admin instanceof Admin ? $this->sendLoginOtp($admin, $pending['channel']) : redirect()->route('admin.login.otp');
    }

    /** @throws ValidationException 422: locked email, wrong / expired code, or too many wrong codes */
    public function verifyOtp(Request $request): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:10']])['code'];
        $pending = $request->session()->get('admin_otp');
        $admin = $pending ? Admin::query()->where('email', $pending['email'])->where('is_active', true)->first() : null;

        if (! $admin instanceof Admin) {
            return redirect()->route('admin.login.otp');
        }

        $this->assertNotLocked($admin->email, 'code');

        try {
            $valid = $this->otpHandler->verify($admin->email, $this->otpHandler::TYPE_ADMIN_LOGIN, $code);
        } catch (Exception $e) {
            throw ValidationException::withMessages(['code' => $e->getMessage()]);
        }

        if (! $valid) {
            RateLimiter::hit($this->lockKey($admin->email), self::LOCK_SECONDS);
            ApplicationLog::record('admin_auth', 'login_failed', $admin->admin_id, ['method' => 'otp', 'reason' => 'wrong_code'], $admin->admin_id);
            throw ValidationException::withMessages(['code' => 'This code is wrong or has expired.']);
        }

        RateLimiter::clear($this->lockKey($admin->email));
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
            $email = mb_strtolower(trim((string) $this->socialProvider($provider)->user()->getEmail()));
        } catch (Throwable) {
            return redirect()->route('admin.login')->withErrors(['email' => 'Could not sign in with ' . ucfirst($provider) . '. Please try again.']);
        }

        $admin = $email === '' ? null : Admin::query()->where('email', $email)->first();

        if (! $admin instanceof Admin || ! $admin->is_active) {
            ApplicationLog::record('admin_auth', 'login_failed', $admin?->admin_id, ['email' => $email, 'method' => $provider, 'reason' => $admin ? 'inactive' : 'no_account'], $admin?->admin_id);

            return redirect()->route('admin.login')->withErrors(['email' => $email === ''
                ? 'Your ' . ucfirst($provider) . ' account did not share an email address.'
                : ($admin instanceof Admin ? self::INACTIVE : self::NO_ACCOUNT)]);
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

        $email = mb_strtolower(trim($credentials['email']));
        $lockKey = $this->lockKey($email);
        $this->assertNotLocked($email);

        $admin = Admin::query()->where('email', $email)->first();

        if (! $admin instanceof Admin) {
            RateLimiter::hit($lockKey, self::LOCK_SECONDS);
            ApplicationLog::record('admin_auth', 'login_failed', null, ['email' => $email, 'method' => 'password', 'reason' => 'no_account']);
            throw ValidationException::withMessages(['email' => self::NO_ACCOUNT]);
        }

        if (! Hash::check($credentials['password'], $admin->password)) {
            RateLimiter::hit($lockKey, self::LOCK_SECONDS);
            ApplicationLog::record('admin_auth', 'login_failed', $admin->admin_id, ['method' => 'password', 'reason' => 'wrong_password'], $admin->admin_id);
            throw ValidationException::withMessages(['password' => 'The password you entered is incorrect.']);
        }

        // Checked after the password, so the account status is revealed only to someone who knows it.
        if (! $admin->is_active) {
            ApplicationLog::record('admin_auth', 'login_failed', $admin->admin_id, ['method' => 'password', 'reason' => 'inactive'], $admin->admin_id);
            throw ValidationException::withMessages(['email' => self::INACTIVE]);
        }

        RateLimiter::clear($lockKey);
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

    /** @throws ValidationException 422: unknown email, inactive account, or a link requested too recently */
    public function sendResetLink(Request $request): RedirectResponse
    {
        $email = mb_strtolower(trim($request->validate(['email' => ['required', 'email', 'max:150']])['email']));
        $admin = Admin::query()->where('email', $email)->first();

        if (! $admin instanceof Admin) {
            throw ValidationException::withMessages(['email' => self::NO_ACCOUNT]);
        }

        if (! $admin->is_active) {
            throw ValidationException::withMessages(['email' => self::INACTIVE]);
        }

        $status = Password::broker('admins')->sendResetLink(['email' => $email]);
        ApplicationLog::record('admin_auth', 'reset_link_requested', $admin->admin_id, ['status' => $status], $admin->admin_id);

        if ($status === Password::RESET_THROTTLED) {
            throw ValidationException::withMessages(['email' => 'A reset link was sent just now. Please wait a minute before asking again.']);
        }

        return back()->with('status', "A password reset link has been sent to {$email}. It is valid for 30 minutes.");
    }

    public function showResetPassword(Request $request, string $token): View
    {
        return view('admin.reset-password', ['token' => $token, 'email' => (string) $request->query('email', '')]);
    }

    /** @throws ValidationException 422: invalid / expired link, or a weak new password */
    public function resetPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()->symbols()],
        ]);
        $data['email'] = mb_strtolower(trim($data['email']));

        $status = Password::broker('admins')->reset($data, static function (Admin $admin, string $password): void {
            $admin->forceFill(['password' => $password])->save();
            ApplicationLog::record('admin_auth', 'password_reset', $admin->admin_id, null, $admin->admin_id);
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => $status === Password::INVALID_USER ? self::NO_ACCOUNT : 'This reset link is invalid or has expired. Please request a new one.',
            ]);
        }

        return redirect()->route('admin.login')->with('status', 'Your password has been reset. Please log in with the new password.');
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

    /** Password and OTP sign-in share one counter per email, on top of the per-IP route throttles, so guessing spread over many IPs is stopped too. */
    private function lockKey(string $email): string
    {
        return 'admin-login:' . sha1($email);
    }

    /** @throws ValidationException 422 while the email is locked */
    private function assertNotLocked(string $email, string $field = 'email'): void
    {
        if (RateLimiter::tooManyAttempts($this->lockKey($email), self::MAX_ATTEMPTS)) {
            ApplicationLog::record('admin_auth', 'login_locked', null, ['email' => $email]);
            throw ValidationException::withMessages([$field => 'Too many failed sign-ins for this account. Try again in ' . max(1, (int) ceil(RateLimiter::availableIn($this->lockKey($email)) / 60)) . ' minute(s).']);
        }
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
            $otp = $this->otpHandler->generate($admin->email, $this->otpHandler::TYPE_ADMIN_LOGIN);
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

        return redirect()->route('admin.login.otp.verify')->with('status', 'A ' . $this->otpHandler::DEFAULT_LENGTH . '-digit code has been sent. It is valid for ' . $this->otpHandler::EXPIRY_MINUTES . ' minutes.');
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
