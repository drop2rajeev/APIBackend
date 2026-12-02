<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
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

    /** Social providers the panel supports; each shows only when services.socialite.{key}.enabled is true. */
    private const array SOCIAL_PROVIDERS = ['google' => GoogleProvider::class, 'github' => GithubProvider::class];

    public function showLogin(): View
    {
        return view('admin.login', ['socialProviders' => array_values(array_filter(array_keys(self::SOCIAL_PROVIDERS), $this->socialEnabled(...)))]);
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
            return redirect()->route('admin.login')->withErrors(['email' => $email === ''
                ? 'Your ' . ucfirst($provider) . ' account did not share an email address.'
                : ($admin instanceof Admin ? self::INACTIVE : self::NO_ACCOUNT)]);
        }

        Auth::guard('admin')->login($admin);
        request()->session()->regenerate();

        return redirect()->intended(route('admin.dashboard'));
    }

    /** @throws ValidationException 422: unknown email, wrong password, or inactive account (each with its own message) */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $admin = Admin::query()->where('email', mb_strtolower(trim($credentials['email'])))->first();

        if (! $admin instanceof Admin) {
            throw ValidationException::withMessages(['email' => self::NO_ACCOUNT]);
        }

        if (! Hash::check($credentials['password'], $admin->password)) {
            throw ValidationException::withMessages(['password' => 'The password you entered is incorrect.']);
        }

        // Checked after the password, so the account status is revealed only to someone who knows it.
        if (! $admin->is_active) {
            throw ValidationException::withMessages(['email' => self::INACTIVE]);
        }

        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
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
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => $status === Password::INVALID_USER ? self::NO_ACCOUNT : 'This reset link is invalid or has expired. Please request a new one.',
            ]);
        }

        return redirect()->route('admin.login')->with('status', 'Your password has been reset. Please log in with the new password.');
    }

    public function showVerifyNotice(Request $request): View|RedirectResponse
    {
        return $request->user()->hasVerifiedEmail() ? redirect()->route('admin.dashboard') : view('admin.verify-email');
    }

    /** Signed link from the email; the request checks the id and email hash belong to the logged-in admin. */
    public function verifyEmail(EmailVerificationRequest $request): RedirectResponse
    {
        $request->fulfill();

        return redirect()->route('admin.dashboard')->with('status', 'Your email address is verified. Welcome to the control centre.');
    }

    public function resendVerification(Request $request): RedirectResponse
    {
        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', "A new verification link has been sent to {$request->user()->email}. It is valid for 60 minutes.");
    }

    private function socialProvider(string $provider): AbstractProvider
    {
        abort_unless(isset(self::SOCIAL_PROVIDERS[$provider]) && $this->socialEnabled($provider), 404);

        // Same app credentials as the API login, but the panel has its own callback URL.
        return Socialite::buildProvider(self::SOCIAL_PROVIDERS[$provider], [
            ...config("services.socialite.{$provider}"),
            'redirect' => route('admin.social.callback', $provider),
        ]);
    }

    /** Switched on and fully configured; a provider missing its credentials stays hidden instead of failing on click. */
    private function socialEnabled(string $provider): bool
    {
        $config = (array) config("services.socialite.{$provider}");

        return ($config['enabled'] ?? false) && ! empty($config['client_id']) && ! empty($config['client_secret']);
    }
}
