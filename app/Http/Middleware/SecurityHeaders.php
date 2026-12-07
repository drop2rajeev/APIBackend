<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author  Rajeev Prakash
 * @purpose Browser security headers on every response; HTML pages (admin panel) also get a nonce-based CSP so injected scripts never run.
 */
final class SecurityHeaders
{
    /** Firebase web push (admin bell) is the only outside service the panel's scripts talk to. */
    private const string FIREBASE = 'https://*.googleapis.com https://www.gstatic.com';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if (str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            $dev = $this->viteDevServer();
            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$nonce}' " . self::FIREBASE . " {$dev}",
                // Bootstrap and a few views use style="" attributes; styles cannot run code.
                "style-src 'self' 'unsafe-inline' {$dev}",
                "img-src 'self' data: blob: https:",
                "font-src 'self' data:",
                "connect-src 'self' " . self::FIREBASE . ' ' . str_replace('http', 'ws', $dev) . " {$dev}",
                "worker-src 'self'",
                "frame-ancestors 'none'",
                "base-uri 'self'",
                "form-action 'self'",
                "object-src 'none'",
            ]));
        }

        return $response;
    }

    /** Local only: the Vite dev server origin from public/hot, so `npm run dev` keeps working under the CSP. */
    private function viteDevServer(): string
    {
        $hot = public_path('hot');

        return app()->isLocal() && is_file($hot) ? rtrim(trim((string) file_get_contents($hot)), '/') : '';
    }
}
