<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Traits\ApiResponses;
use App\Traits\UsesHandlers;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose The whole error flow: exception → API JSON, and system faults → deduplicated, rate-capped alert to chat platforms.
 */
final class ExceptionHandler
{
    use ApiResponses, UsesHandlers;

    /** MySQL driver codes caused by the request payload → [status, message]; any other DB error is a 500. */
    public const array MYSQL_CLIENT_ERRORS = [
        1062 => [409, 'Duplicate entry.'],
        1451 => [409, 'This record is in use and cannot be deleted.'],
        1452 => [422, 'Invalid reference: the related record does not exist.'],
        1048 => [422, 'A required field is missing.'],
        1364 => [422, 'A required field is missing.'],
        1406 => [422, 'A value is too long.'],
        1264 => [422, 'A number is out of range.'],
        1292 => [422, 'Invalid date or value format.'],
        1366 => [422, 'Invalid value format.'],
        3819 => [422, 'A value is not in the required format.'],
    ];

    /** The same client errors on pgsql, keyed by SQLSTATE (MySQL's SQLSTATE 23000 is too broad, hence driver codes above). */
    public const array PGSQL_CLIENT_ERRORS = [
        '23505' => [409, 'Duplicate entry.'],
        '23503' => [422, 'Invalid reference: the related record does not exist, or this record is in use.'],
        '23502' => [422, 'A required field is missing.'],
        '22001' => [422, 'A value is too long.'],
        '22003' => [422, 'A number is out of range.'],
        '22007' => [422, 'Invalid date or value format.'],
        '22008' => [422, 'Invalid date or value format.'],
        '22P02' => [422, 'Invalid value format.'],
        '23514' => [422, 'A value is not in the required format.'],
    ];

    /** Request attribute set once this request alerted, so its 5xx response does not alert again. */
    private const string REPORTED_FLAG = 'error_alert_reported';

    /** Framework render hook: answers API requests, sends a rate-limited (429) or expired (419) admin form back with a message; null lets Laravel render the rest. */
    public function render(Throwable $exception, Request $request): ?Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return $this->toResponse($exception);
        }

        if ($exception instanceof ThrottleRequestsException && $request->is('admin', 'admin/*')) {
            $seconds = max(1, (int) ($exception->getHeaders()['Retry-After'] ?? 60));

            return redirect()->to(url()->previous(route('admin.login')))
                ->withInput($request->except(['password', 'password_confirmation', 'code', '_token']))
                ->with('error', "Too many attempts. Please wait {$seconds} second" . ($seconds === 1 ? '' : 's') . ' and try again.');
        }

        // 419: the form outlived its session (idle timeout, tab left open); send it back with a message instead of a bare "Page Expired".
        if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 419 && $request->is('admin', 'admin/*')) {
            return redirect()->to(url()->previous(route('admin.login')))
                ->withInput($request->except(['password', 'password_confirmation', 'code', '_token']))
                ->with('error', 'Your session expired. Please try again.');
        }

        return null;
    }

    /** $message replaces only 5xx text; a 4xx keeps its own so the user sees why. */
    public function toResponse(Throwable $exception, ?string $message = null): JsonResponse
    {
        return match (true) {
            $exception instanceof ValidationException => $this->respondValidationError($exception->errors()),
            $exception instanceof AuthenticationException => $this->respondError('Unauthenticated', 401),
            $exception instanceof AuthorizationException => $this->respondError($exception->getMessage() ?: 'Forbidden', 403),
            $exception instanceof ModelNotFoundException,
            $exception instanceof NotFoundHttpException && $exception->getPrevious() instanceof ModelNotFoundException => $this->respondError('Resource not found', 404),
            $exception instanceof NotFoundHttpException => $this->respondError('Route not found', 404),
            $exception instanceof MethodNotAllowedHttpException => $this->respondError('Method not allowed', 405),
            $exception instanceof ThrottleRequestsException => $this->respondError('Too many requests. Please try again later.', 429, null, $exception->getHeaders()),
            $exception instanceof HttpExceptionInterface => $this->httpResponse($exception, $message),
            $exception instanceof QueryException => $this->databaseResponse($exception, $message),
            default => $this->genericResponse($exception, $message),
        };
    }

    /** Framework report hook: every reported exception (HTTP, queue, scheduler, console) lands here; only system faults alert. */
    public function report(Throwable $exception): void
    {
        if ($this->isSystemIssue($exception)) {
            $this->alert($exception);
        }
    }

    /** A 5xx answered without an exception (controller respondError(..., 500)). */
    public function reportResponse(string $message, int $status): void
    {
        if (! $this->isHttpRequest() || request()->attributes->get(self::REPORTED_FLAG) !== true) {
            $this->alert(new RuntimeException($message, $status));
        }
    }

    /** A fault in our system, not a caller's mistake: anything that is not a 4xx by type, status or thrown code. */
    public function isSystemIssue(Throwable $exception): bool
    {
        return match (true) {
            $exception instanceof ValidationException,
            $exception instanceof AuthenticationException,
            $exception instanceof AuthorizationException,
            $exception instanceof ModelNotFoundException => false,
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode() >= 500,
            $exception instanceof QueryException => self::clientDatabaseError($exception) === null,
            default => ! ((int) $exception->getCode() >= 400 && (int) $exception->getCode() < 500),
        };
    }

    /** Runs on a queue worker; never throws, so a broken webhook cannot alert about itself. */
    public function deliverAlert(array $alert, array $platforms): void
    {
        foreach ($platforms as $platform) {
            try {
                // A new platform (Slack, Teams …) = one send method + one arm here + its webhook in config/services.php (error_alert) and its name in APP_SETTINGS.error_alert.platforms.
                match ($platform) {
                    'google_chat' => $this->sendGoogleChat($alert),
                    default => throw new RuntimeException("Unknown error alert platform [{$platform}]."),
                };
            } catch (Throwable $e) {
                Log::warning('Error alert failed', ['platform' => $platform, 'error' => $e->getMessage()]);
            }
        }
    }

    /** [status, message] when the payload caused the DB error (MySQL by driver code, pgsql by SQLSTATE); null for a real system fault. */
    private static function clientDatabaseError(QueryException $exception): ?array
    {
        return config("database.connections.{$exception->getConnectionName()}.driver") === 'pgsql'
            ? self::PGSQL_CLIENT_ERRORS[(string) ($exception->errorInfo[0] ?? '')] ?? null
            : self::MYSQL_CLIENT_ERRORS[(int) ($exception->errorInfo[1] ?? 0)] ?? null;
    }

    private function httpResponse(HttpExceptionInterface $exception, ?string $message): JsonResponse
    {
        $status = $exception->getStatusCode();
        $text = $status >= 500 ? ($message ?? ($exception->getMessage() ?: 'Service unavailable')) : ($exception->getMessage() ?: 'Request failed');

        return $this->respondError($text, $status, $status >= 500 ? $this->debugDetails($exception) : null, $exception->getHeaders());
    }

    private function databaseResponse(QueryException $exception, ?string $message): JsonResponse
    {
        $debug = config('app.debug') ? [...$this->debugDetails($exception), 'sql' => $exception->getSql(), 'bindings' => $exception->getBindings()] : null;
        [$status, $text] = self::clientDatabaseError($exception) ?? [500, $message ?? 'Database error'];

        return $status === 422
            ? $this->respondValidationError(['input' => [$text], ...($debug ? ['db_error' => $debug] : [])], $message ?? $text)
            : $this->respondError($status >= 500 ? $text : ($message ?? $text), $status, $debug);
    }

    /** Status comes only from the thrown code: throw new Exception('Not allowed', 403); code 0 or unknown is a 500. */
    private function genericResponse(Throwable $exception, ?string $message): JsonResponse
    {
        // Only the app's own exceptions choose a 4xx code and message; a vendor one (e.g. an HTTP client error carrying a provider's status) is a 500.
        $own = $exception::class === \Exception::class || str_starts_with($exception::class, 'App\\');
        $status = $own ? $this->validStatus((int) $exception->getCode() ?: 500) : 500;

        if ($status === 422) {
            return $this->respondValidationError(['general' => [$exception->getMessage()]]);
        }

        if ($status < 500) {
            return $this->respondError($exception->getMessage(), $status);
        }

        $text = $message ?? ((config('app.debug') ? $exception->getMessage() : '') ?: 'Internal server error');

        return $this->respondError($text, $status, $this->debugDetails($exception));
    }

    /** Exception detail leaves the server only with app.debug on. */
    private function debugDetails(Throwable $exception): ?array
    {
        return config('app.debug')
            ? ['exception' => $exception::class, 'message' => $exception->getMessage(), 'trace' => app_trace($exception)]
            : null;
    }

    /** Alerting must never break the request it reports on, so every failure here becomes a log line. */
    private function alert(Throwable $exception): void
    {
        try {
            $settings = $this->alertSettings();
            $platforms = (array) ($settings['platforms'] ?? []);

            if (! ($settings['enabled'] ?? false) || $platforms === [] || ! app()->environment((array) ($settings['environments'] ?? []))) {
                return;
            }

            if ($this->isHttpRequest()) {
                request()->attributes->set(self::REPORTED_FLAG, true);
            }

            $trace = app_trace($exception);
            // Laravel appends "(Connection: …, SQL: …)" with bound values to DB errors; that never leaves the server.
            $message = (string) preg_replace('/\s*\(Connection: .*$/s', '', $exception->getMessage());

            if (! $this->passesThrottle($settings, md5($exception::class . ($trace['file'] ?? '') . ($trace['line'] ?? '') . $message))) {
                return;
            }

            $endpoint = $this->isHttpRequest() ? request()->method() . ' ' . request()->getPathInfo() : null;
            $params = $endpoint === null ? [] : mask_sensitive_data(request()->except(['password', 'password_confirmation']));

            $alert = [
                'title' => '🚨 ' . Str::upper(app()->environment()) . ' · ' . config('app.name'),
                'time' => now()->format('d-m-Y H:i:s T'),
                'message' => Str::limit($message, 1500),
                'exception' => $exception::class,
                'trace' => $trace,
                'endpoint' => $endpoint,
                'params' => $params === [] ? null : Str::limit((string) json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1500),
            ];

            // Static closure: serialises only the two arrays, not this handler.
            dispatch(static fn () => app(self::class)->deliverAlert($alert, $platforms))->onQueue($settings['queue'] ?? 'default');
        } catch (Throwable $e) {
            rescue(static fn () => Log::warning('Error alert not queued', ['error' => $e->getMessage()]), report: false);
        }
    }

    /** APP_SETTINGS.error_alert; the env fallback in config/services.php when the DB is the thing that is down. */
    private function alertSettings(): array
    {
        try {
            return $this->systemConfig->setting('APP_SETTINGS', 'error_alert') ?? (array) config('services.error_alert');
        } catch (Throwable) {
            return (array) config('services.error_alert');
        }
    }

    /** Checked before queueing, so an error storm never floods the queue: once per error per window, plus a global per-minute cap. */
    private function passesThrottle(array $settings, string $fingerprint): bool
    {
        try {
            if (! Cache::add("error-alert:{$fingerprint}", true, now()->addMinutes((int) ($settings['dedupe_minutes'] ?? 10)))) {
                return false;
            }

            $minuteKey = 'error-alert:minute:' . now()->format('YmdHi');
            Cache::add($minuteKey, 0, now()->addMinutes(2));

            return Cache::increment($minuteKey) <= (int) ($settings['max_per_minute'] ?? 20);
        } catch (Throwable) {
            // Cache down: alert anyway rather than stay silent.
            return true;
        }
    }

    /** Only a routed HTTP request may carry the flag; a queue worker's long-lived request object would silence every later alert. */
    private function isHttpRequest(): bool
    {
        return app()->bound('request') && request()->route() !== null;
    }

    private function sendGoogleChat(array $alert): void
    {
        $webhookUrl = (string) config('services.error_alert.google_chat_webhook');

        if ($webhookUrl === '') {
            throw new RuntimeException('ERROR_ALERT_GOOGLE_CHAT_WEBHOOK is not set.');
        }

        $traceLines = array_map(
            static fn (string $key, mixed $value): string => '<b>' . e(ucfirst($key)) . '</b>: ' . e((string) $value),
            array_keys($alert['trace']),
            $alert['trace'],
        );

        // throw(): Chat answers errors with 4xx/5xx, which would otherwise pass as success.
        Http::timeout(5)->connectTimeout(2)->throw()->post($webhookUrl, [
            'cardsV2' => [[
                'cardId' => 'error-alert',
                'card' => [
                    'header' => ['title' => $alert['title'], 'subtitle' => $alert['time']],
                    'sections' => [[
                        'widgets' => array_values(array_filter([
                            ['decoratedText' => ['topLabel' => 'Message', 'text' => e($alert['message']), 'wrapText' => true]],
                            ['decoratedText' => ['topLabel' => 'Exception', 'text' => e($alert['exception']), 'wrapText' => true]],
                            $alert['endpoint'] === null ? null : ['decoratedText' => ['topLabel' => 'Request', 'text' => e($alert['endpoint']), 'wrapText' => true]],
                            $alert['params'] === null ? null : ['decoratedText' => ['topLabel' => 'Params', 'text' => e($alert['params']), 'wrapText' => true]],
                            $traceLines === [] ? null : ['textParagraph' => ['text' => implode('<br>', $traceLines)]],
                        ])),
                    ]],
                ],
            ]],
        ]);
    }
}
