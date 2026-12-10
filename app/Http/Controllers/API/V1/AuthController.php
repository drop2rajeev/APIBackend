<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AuthRequest;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Every sign-in endpoint of admins (routes/admin.php) and users (routes/api.php); the route decides which.
 */
final class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function login(AuthRequest $request): JsonResponse
    {
        try {
            $session = $this->authService->login(
                $this->audience($request),
                $request->validated('email'),
                $request->validated('password'),
                $request->device(),
            );

            return $this->respondSession($session, 'Signed in');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not sign in.');
        }
    }

    public function register(AuthRequest $request): JsonResponse
    {
        try {
            $this->authService->register($request->validated());

            return $this->respondCreated(message: 'Account created. Please verify your email, then sign in.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not create the account.');
        }
    }

    /** Hidden testing tool: data is true only when the API cleared every limit; the frontends clear their waits only then. */
    public function clearLimits(): JsonResponse
    {
        try {
            return $this->respondSuccess($this->authService->clearLimits(), 'Every sign-in lock and wait is cleared.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not clear the limits.');
        }
    }

    public function socialProviders(): JsonResponse
    {
        return $this->respondSuccess($this->authService->socialProviders());
    }

    public function socialRedirect(Request $request, string $provider): JsonResponse
    {
        try {
            return $this->respondSuccess($this->authService->socialRedirect($this->audience($request), $provider));
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not start the sign-in.');
        }
    }

    public function socialCallback(AuthRequest $request, string $provider): JsonResponse
    {
        try {
            $session = $this->authService->socialLogin(
                $this->audience($request),
                $provider,
                $request->validated('state'),
                $request->device(),
            );

            return $this->respondSession($session, 'Signed in');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not sign in.');
        }
    }

    /** Called with the refresh token as the bearer token. */
    public function refresh(AuthRequest $request): JsonResponse
    {
        try {
            $session = $this->authService->refresh(
                $this->authUser,
                $this->authUser->currentAccessToken(),
                $request->validated(),
            );

            return $this->respondSession($session, 'Session renewed');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not renew the session.');
        }
    }

    public function logout(): JsonResponse
    {
        try {
            $this->authService->logout($this->authUser, $this->authUser->currentAccessToken());

            return $this->respondSuccess(message: 'Signed out');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not sign out.');
        }
    }

    public function logoutAll(): JsonResponse
    {
        try {
            $this->authService->logoutAll($this->authUser);

            return $this->respondSuccess(message: 'Signed out of every device');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not sign out.');
        }
    }

    /** The accounts this person works in; is_current marks the one this sign-in is tied to. */
    public function workplaces(): JsonResponse
    {
        $currentClientId = $this->authUser->currentAccessToken()->bound_client_id;

        return $this->respondSuccess($this->authService->workplaces($this->authUser, $currentClientId));
    }

    /** A new token pair tied to the chosen account; client_id null = set up one's own business. */
    public function switchWorkplace(AuthRequest $request): JsonResponse
    {
        $clientId = $request->validated('client_id');

        try {
            $session = $this->authService->switchWorkplace(
                $this->authUser,
                $this->authUser->currentAccessToken(),
                $clientId === null ? null : (int) $clientId,
            );

            return $this->respondSession($session, 'Workplace opened');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not open the workplace.');
        }
    }

    public function myProfile(): JsonResponse
    {
        return $this->respondSuccess($this->authService->profile($this->authUser));
    }

    public function forgotPassword(AuthRequest $request): JsonResponse
    {
        try {
            $this->authService->sendResetLink($this->audience($request), $request->validated('email'));

            return $this->respondSuccess(message: 'If an account matches, a reset link is on its way to its email.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not send the reset link.');
        }
    }

    public function resetPassword(AuthRequest $request): JsonResponse
    {
        try {
            $this->authService->resetPassword($this->audience($request), $request->validated());

            return $this->respondSuccess(message: 'Password changed. Please sign in again.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not change the password.');
        }
    }

    /** Opened from the emailed (signed) link through the person's frontend. */
    public function verifyEmail(Request $request, int $id, string $hash): JsonResponse
    {
        try {
            $this->authService->verifyEmail($this->audience($request), $id, $hash);

            return $this->respondSuccess(message: 'Email verified');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not verify the email.');
        }
    }

    /** Admin routes are named admin.*; everything else serves users. */
    private function audience(Request $request): string
    {
        return $request->routeIs('admin.*') ? 'admin' : 'user';
    }

    private function respondSession(array $session, string $message): JsonResponse
    {
        return $this->respondSuccess(
            [...$session['tokens'], 'person' => $this->authService->profile($session['person'])],
            $message,
        );
    }
}
