<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Traits\ApiResponses;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose: To handle All type of Exception in the core
 */
class ExceptionHandler
{
    use ApiResponses;

    /** Error details (message, trace, SQL) leave the server only when this is true. */
    private readonly bool $isDebug;

    /** Set while the alert path runs, so nothing it triggers (a log, a response, a failing webhook) can alert again; reset in finally, so it never outlives a request. */
    private static bool $isReporting = false;

    public function __construct()
    {
        $this->isDebug = (bool) config('app.debug');
    }

    /** A caller's $message replaces only unexpected (5xx / DB) messages; 4xx keep their own so users still see why. */
    public function handle(Throwable $exception, Request $request, ?string $message = null)
    {
        // Only handle API requests or JSON expected
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null;
        }

        // 1. Validation Exception (422)
        if ($exception instanceof ValidationException) {
            return $this->respondValidationError($exception->errors());
        }

        // 2. Authentication Exception (401)
        elseif ($exception instanceof AuthenticationException) {
            return $this->respondUnauthorized('Unauthenticated');
        }

        // 3. Authorization Exception (403)
        elseif ($exception instanceof AuthorizationException) {
            return $this->respondForbidden('Forbidden');
        }

        // 4. Model Not Found (404)
        elseif ($exception instanceof ModelNotFoundException) {
            return $this->respondError('Resource not found', 404);
        } elseif ($exception instanceof NotFoundHttpException && $exception->getPrevious() instanceof ModelNotFoundException) {
            return $this->respondError('Resource not found', 404);
        }

        // 5. Method Not Allowed (405)
        elseif ($exception instanceof MethodNotAllowedHttpException) {
            return $this->respondError('Method Not Allowed', 405)->withHeaders($exception->getHeaders());
        }

        // 6. Throttle / Rate limit (429) — before HttpException, which it extends, or this branch never runs
        elseif ($exception instanceof ThrottleRequestsException) {
            // The message names the wait, so the frontends only show it; Retry-After / X-RateLimit-* stay for the countdown.
            $seconds = max(1, (int) ($exception->getHeaders()['Retry-After'] ?? 60));

            return $this->respondError('Too many requests. Try again in '.waitText($seconds).'.', 429)->withHeaders($exception->getHeaders());
        }

        // 7. HTTP Exceptions (404, 403, 500 etc.)
        elseif ($exception instanceof HttpException) {
            return $this->respondError(
                ($exception->getStatusCode() >= 500 ? $message : null) ?? ($exception->getMessage() ?: 'HTTP Error'),
                (int) $exception->getStatusCode()
            )->withHeaders($exception->getHeaders());
        }

        // 8. Database / Query Exception (500)
        elseif ($exception instanceof QueryException) {
            return $this->handleDBException($exception, $message);
        }

        // 9. Fallback for unexpected exceptions
        else {
            // Only an ApiException picks its status; a library's code (a PDO SQLSTATE, a carrier's 404) never becomes a user answer.
            $statusCode = $exception instanceof ApiException ? $this->getValidStatus($exception->getCode() ?: 500) : 500;
            $headers = $exception instanceof ApiException ? $exception->headers : [];

            // Handle generic 422 exceptions as ValidationError
            if ($statusCode === 422) {
                $errors = ['general' => [$exception->getMessage()]];

                return $this->respondValidationError($errors)->withHeaders($headers);
            }

            // Handle Generic 404, and 409 Exception
            if (in_array($statusCode, [404, 409])) {
                return $this->respondError($exception->getMessage(), $statusCode)->withHeaders($headers);
            }

            // Reported with the real exception: respondError() below only carries a message, so with debug off the alert would lose its throw line.
            $this->reportSystemError($exception);

            // A 5xx's raw text and trace leave the server only with debug on; a 4xx keeps its text so the user sees why.
            $message = $statusCode >= 500
                ? ($message ?? (($this->isDebug ? $exception->getMessage() : '') ?: 'Internal Server Error'))
                : ($exception->getMessage() ?: 'Internal Server Error');
            $errorTrace = $this->isDebug ? ['exception' => $this->resolveAppTrace($exception)] : null;

            return $this->respondError($message, $statusCode, $errorTrace)->withHeaders($headers);
        }
    }

    /** The one way in for alerts: log_exception() and every error response land here; only a system issue is notified. */
    public function reportSystemError(Throwable $exception, bool $fromResponse = false): void
    {
        if (self::$isReporting) {
            return;
        }

        self::$isReporting = true;

        try {
            // A handled exception already reported its real throw line; the response built from it must not alert again.
            if (! $this->isSystemIssue($exception) || ($fromResponse && request()->attributes->get('error_reported'))) {
                return;
            }

            request()->attributes->set('error_reported', true);
            // Every service to alert is chosen here, so callers never pass one.
            $this->notifyErrorAlert($exception, ['google_chat']);
        } catch (Throwable $alertException) {
            // Alerting must never break the response it is reporting on; rescue() keeps a broken log channel from throwing out of this catch.
            rescue(static fn () => Log::warning('Error alert not queued', ['error' => $alertException->getMessage()]), report: false);
        } finally {
            self::$isReporting = false;
        }
    }

    /** Database states caused by the request payload (pgsql SQLSTATE); handleDBException() answers them with a 4xx. */
    private const PGSQL_CLIENT_ERRORS = ['22P02', '22007', '22003', '22001', '42804', '23502', '23505', '23503'];

    /** MySQL sends most of these as SQLSTATE 23000 / HY000, so its driver code is mapped onto the pgsql state with the same meaning. */
    private const MYSQL_CLIENT_ERRORS = [
        1062 => '23505', // duplicate entry
        1451 => '23503', // row still referenced
        1452 => '23503', // reference does not exist
        1048 => '23502', // column cannot be null
        1364 => '23502', // field has no default value
        1264 => '22003', // number out of range
        1292 => '22007', // incorrect date / time value
        1366 => '22P02', // incorrect value for the column type
        1406 => '22001', // data too long
    ];

    /** Most alert cards a service gets per minute, so a burst of distinct errors cannot flood the channel or its webhook rate limit. */
    private const ALERTS_PER_MINUTE = 20;

    /** A fault in our system, not a caller's mistake: anything that is not a 4xx by type, status or thrown code. */
    private function isSystemIssue(Throwable $exception): bool
    {
        return match (true) {
            $exception instanceof ValidationException,
            $exception instanceof AuthenticationException,
            $exception instanceof AuthorizationException,
            $exception instanceof ModelNotFoundException,
            $exception instanceof ThrottleRequestsException => false,
            $exception instanceof HttpException => $exception->getStatusCode() >= 500,
            $exception instanceof QueryException => ! in_array($this->sqlStateOf($exception), self::PGSQL_CLIENT_ERRORS, true),
            // Only an ApiException with a 4xx is the caller's; anything else is ours.
            $exception instanceof ApiException => ! ($exception->getCode() >= 400 && $exception->getCode() < 500),
            default => true,
        };
    }

    /** Queue one alert per unique error to each service; a queue worker sends it. */
    private function notifyErrorAlert(Throwable $exception, array $services): void
    {
        try {
            // Inside the try: log_exception() may run before config is booted, and must not throw from here.
            $environment = app()->environment();
            if ($services === [] || ! in_array($environment, ['staging', 'uat', 'production'], true)) {
                return;
            }

            // The same frame the staging debug response shows.
            $trace = $this->resolveAppTrace($exception);
            // Laravel appends "(Connection: …, Host: …, SQL: …)" with the bound values to a DB error; that tail never leaves the server or splits the dedupe.
            $message = (string) preg_replace('/\s*\(Connection: .*$/s', '', $exception->getMessage());
            $fingerprint = md5($exception::class.$trace['file'].$trace['line'].$message);

            // Captured now: the queued job runs on a worker, where there is no request.
            $endpoint = request()->route() === null ? null : request()->method().' '.request()->getPathInfo();
            $params = $endpoint === null ? [] : request()->all();
            // Credentials and personal data never leave the server, at any depth; matched on whole words of the snake_cased key, so "shipping" is not a "pin".
            $secretWords = 'pass|password|pwd|token|secret|otp|pin|cvv|cvc|iban|bic|swift|sort_?code|account_?(no|number)|card'
                .'|authorization|bearer|jwt|cookie|session|api_?key|private_?key|credentials?|signature'
                .'|email|phone|mobile|telephone|address|add|city|postcode|zip|dob|birth';

            array_walk_recursive($params, static function (mixed &$value, int|string $key) use ($secretWords): void {
                // The OAuth code and state sign a person in: exact keys only, so hsn_code stays readable.
                $isSignInKey = in_array($key, ['code', 'state'], true);
                $isSecretKey = preg_match('/(^|_)('.$secretWords.')(_|\d|$)/', Str::snake((string) $key)) === 1;

                if ($isSignInKey || $isSecretKey) {
                    $value = '***';
                }
            });

            dispatch(function () use ($services, $message, $trace, $fingerprint, $environment, $endpoint, $params): void {
                // Same guard as reportSystemError(), so a failing webhook call cannot alert again.
                if (self::$isReporting) {
                    return;
                }

                self::$isReporting = true;

                try {
                    $alert = [
                        'title' => '🚨 '.Str::upper($environment).' Error',
                        'time' => now()->format('d-m-Y H:i:s T'),
                        'message' => Str::limit($message, 1500),
                        // As the staging debug response shows it, minus args (they may carry request data).
                        'trace' => array_diff_key($trace, ['args' => true]),
                        'endpoint' => $endpoint,
                        'params' => $params === []
                            ? null
                            : Str::limit((string) json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1500),
                    ];

                    foreach (array_unique($services) as $service) {
                        // Each service sends through its own method; an unknown one is ignored.
                        $send = match ($service) {
                            'google_chat' => $this->sendGoogleChatAlert(...),
                            default => null,
                        };

                        if ($send === null) {
                            continue;
                        }

                        // Once per 10 minutes per error, and at most ALERTS_PER_MINUTE cards per service across all errors.
                        try {
                            if (! Cache::add("error-alert:{$service}:{$fingerprint}", true, now()->addMinutes(10))) {
                                continue;
                            }

                            $minuteKey = "error-alert:{$service}:minute:".now()->format('YmdHi');
                            Cache::add($minuteKey, 0, now()->addMinutes(2));
                            if (Cache::increment($minuteKey) > self::ALERTS_PER_MINUTE) {
                                continue;
                            }
                        } catch (Throwable) {
                            // Cache down: alert anyway rather than stay silent.
                        }

                        try {
                            $send($alert);
                        } catch (Throwable $sendException) {
                            // One service failing must not stop the others; logged only past the dedupe and cap, so a Chat outage stays bounded.
                            $context = [
                                'service' => $service,
                                'fingerprint' => $fingerprint,
                                'error' => $sendException->getMessage(),
                            ];
                            rescue(static fn () => Log::warning('Error alert failed', $context), report: false);
                        }
                    }
                } finally {
                    self::$isReporting = false;
                }
            })->onQueue('default');
        } catch (Throwable $alertException) {
            // Alerting must never break the response it is reporting on.
            rescue(static fn () => Log::warning('Error alert not queued', ['error' => $alertException->getMessage()]), report: false);
        }
    }

    /** @param array{title: string, time: string, message: string, endpoint: ?string, params: ?string, trace: array<string, mixed>} $alert */
    private function sendGoogleChatAlert(array $alert): void
    {
        $webhookUrl = (string) config('services.api_error_alert.google_chat.webhook_url');
        if ($webhookUrl === '') {
            throw new \RuntimeException('API_ERROR_ALERT_WEBHOOK_URL is empty in the loaded config.');
        }

        // One labelled line per filled field; an empty one is left out.
        $labelled = static function (string $label, ?string $text): ?array {
            if ($text === null) {
                return null;
            }

            return ['decoratedText' => ['topLabel' => $label, 'text' => e($text), 'wrapText' => true]];
        };

        // One "<b>Key</b>: value" line per trace field; Chat renders <b> and <br>.
        $traceLines = array_map(
            static function (string $key, mixed $value): string {
                $text = is_scalar($value) ? (string) $value : (string) json_encode($value);

                return '<b>'.e(ucfirst($key)).'</b>: '.e($text);
            },
            array_keys($alert['trace']),
            array_values($alert['trace']),
        );
        $traceParagraph = $traceLines === [] ? null : ['textParagraph' => ['text' => implode('<br>', $traceLines)]];

        // throw(): a 4xx/5xx from Chat is otherwise a silent "success".
        Http::timeout(3)->throw()->post($webhookUrl, [
            'cardsV2' => [[
                'cardId' => 'production-error',
                'card' => [
                    'header' => ['title' => $alert['title'], 'subtitle' => $alert['time']],
                    // One open section: the message, then the trace right under it — nothing to expand.
                    'sections' => [[
                        'widgets' => array_values(array_filter([
                            $labelled('Message', $alert['message']),
                            $labelled('Request', $alert['endpoint']),
                            $labelled('Params', $alert['params']),
                            $traceParagraph,
                        ])),
                    ]],
                ],
            ]],
        ]);
    }

    /** Map a code to a status the app uses (2xx, its own 4xx, 5xx); a foreign code such as a carrier's 402 or a PDO SQLSTATE becomes 500. */
    public function getValidStatus(string|int $statusCode): int
    {
        $statusCode = (int) $statusCode;

        $isAppStatus = ($statusCode >= 200 && $statusCode <= 299)
            || ($statusCode >= 500 && $statusCode <= 599)
            || in_array($statusCode, [400, 401, 403, 404, 405, 409, 422, 429], true);

        return $isAppStatus ? $statusCode : 500;
    }

    /** Get File Trace to get the Exact Root Cause of The Error */
    public function resolveAppTrace(Throwable $exception): array
    {
        // Our code, minus the response plumbing, so a respondError() 5xx points at the controller line that asked for it.
        $isOwnCode = static fn (string $file): bool => str_contains($file, DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR)
            && ! str_ends_with($file, DIRECTORY_SEPARATOR.'ApiResponses.php')
            && $file !== __FILE__;
        $frames = $exception->getTrace();

        // The throw site is never in getTrace(); when it is our code, it is the answer, named by the function it was thrown in.
        if ($isOwnCode($exception->getFile())) {
            return array_filter([
                'file' => $exception->getFile(),
                'class' => $frames[0]['class'] ?? null,
                'function' => $frames[0]['function'] ?? null,
                'line' => $exception->getLine(),
                'type' => $frames[0]['type'] ?? null,
            ]);
        }

        // Otherwise the first of our lines on the stack, named by the function that line runs in (the next frame); args never leave.
        foreach ($frames as $index => $frame) {
            if ($isOwnCode($frame['file'] ?? '')) {
                return array_filter([
                    'file' => $frame['file'],
                    'class' => $frames[$index + 1]['class'] ?? null,
                    'function' => $frames[$index + 1]['function'] ?? null,
                    'line' => $frame['line'] ?? null,
                    'type' => $frames[$index + 1]['type'] ?? null,
                ]);
            }
        }

        return [
            'file' => $exception->getFile(),
            'class' => get_class($exception),
            'line' => $exception->getLine(),
        ];
    }

    /** The pgsql SQLSTATE for the error, whichever database raised it. */
    private function sqlStateOf(QueryException $exception): ?string
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $isMysql = in_array(DB::connection($exception->getConnectionName())->getDriverName(), ['mysql', 'mariadb'], true);

        return $isMysql && isset(self::MYSQL_CLIENT_ERRORS[$driverCode])
            ? self::MYSQL_CLIENT_ERRORS[$driverCode]
            : ($exception->errorInfo[0] ?? null);
    }

    public function handleDBException(QueryException $exception, ?string $callerMessage = null)
    {
        $sqlState = $this->sqlStateOf($exception);
        $message = $exception->errorInfo[2] ?? $exception->getMessage();

        $trace = $this->resolveAppTrace($exception);

        // SQL and bindings leave the server only with debug on.
        $dbError = $this->isDebug ? [
            'message' => $message,
            'trace' => $trace,
            'sql' => $exception->getSql(),
            'bindings' => $exception->getBindings(),
        ] : [];

        switch ($sqlState) {
            // Payload issues (client mistake → 4xx)
            case '22P02': // invalid_text_representation
            case '22007': // invalid_datetime_format
            case '22003': // numeric_out_of_range
            case '42804': // datatype_mismatch
                $errors = ['input' => ['Invalid input format or datatype mismatch'], 'db_error' => $dbError];

                return $callerMessage !== null ? $this->respondError($callerMessage, 422, $errors) : $this->respondValidationError($errors);
            case '22001': // string_data_right_truncation
                $errors = ['input' => ['A value is too long'], 'db_error' => $dbError];

                return $callerMessage !== null ? $this->respondError($callerMessage, 422, $errors) : $this->respondValidationError($errors);
            case '23502': // not_null_violation
                $errors = ['input' => ['Missing required field'], 'db_error' => $dbError];

                return $callerMessage !== null ? $this->respondError($callerMessage, 422, $errors) : $this->respondValidationError($errors);
            case '23505': // unique_violation
                return $this->respondError(
                    $callerMessage ?? 'Duplicate entry', 409,
                    ['db_error' => $dbError]
                );
            case '23503': // foreign_key_violation
                $errors = ['input' => ['Invalid reference (foreign key constraint failed)'], 'db_error' => $dbError];

                return $callerMessage !== null ? $this->respondError($callerMessage, 422, $errors) : $this->respondValidationError($errors);
                // Everything else → real DB/system issue
            default:
                // Reported with the real exception: the response only says "Database Error", so distinct DB faults would collapse into one alert.
                $this->reportSystemError($exception);

                return $this->respondError(
                    $callerMessage ?? 'Database Error', 500,
                    ['db_error' => $dbError]
                );
        }
    }
}
