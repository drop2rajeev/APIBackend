<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author  Rajeev Prakash
 * @purpose Dangerous admin actions need the password re-entered within the last 15 minutes; afterwards the admin returns to the page they were on.
 */
final class ConfirmAdminPassword
{
    public const int WINDOW_SECONDS = 900;

    public function handle(Request $request, Closure $next): Response
    {
        if (time() - (int) $request->session()->get('admin.password_confirmed_at', 0) < self::WINDOW_SECONDS) {
            return $next($request);
        }

        // Laravel's password.confirm would send the admin back to this POST URL as a GET (405), so return to the form's page instead.
        $request->session()->put('url.intended', url()->previous(route('admin.dashboard')));

        return redirect()->route('admin.password.confirm')->with('status', 'Please confirm your password to continue. You will not be asked again for 15 minutes.');
    }
}
