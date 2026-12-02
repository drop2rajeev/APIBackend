<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * @author  Rajeev Prakash
 * @purpose Global helpers: Redis cache shortcuts, sensitive-data masking and app-level exception trace.
 */

if (! function_exists('redis_key')) {
    /** Join key parts with ":"; an array part becomes "k_v" pairs, e.g. redis_key('business', 5, 'settings'). */
    function redis_key(string|int|array ...$parts): string
    {
        return implode(':', array_map(
            static fn (string|int|array $part): string => is_array($part)
                ? implode(':', array_map(static fn ($k, $v): string => "{$k}_{$v}", array_keys($part), $part))
                : (string) $part,
            $parts,
        ));
    }
}

if (! function_exists('redis_remember')) {
    /** Cached value of $key, or the callback's result stored for $ttl seconds; values round-trip as JSON (arrays come back associative). */
    function redis_remember(string $key, int $ttl, callable $callback): mixed
    {
        $cached = Redis::connection()->get($key);

        if ($cached !== null) {
            return json_decode($cached, true);
        }

        $value = $callback();

        if ($value !== null) {
            Redis::connection()->setex($key, $ttl, json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        return $value;
    }
}

if (! function_exists('redis_get')) {
    /** Cached value of $key without filling it; null when missing. */
    function redis_get(string $key): mixed
    {
        $cached = Redis::connection()->get($key);

        return $cached === null ? null : json_decode($cached, true);
    }
}

if (! function_exists('redis_forget')) {
    function redis_forget(string ...$keys): int
    {
        return (int) Redis::connection()->del(...$keys);
    }
}

if (! function_exists('redis_forget_pattern')) {
    /** Delete keys matching a glob (without the connection prefix) using SCAN, never KEYS, so Redis is not blocked. */
    function redis_forget_pattern(string $pattern, int $batch = 500): int
    {
        $redis = Redis::connection();
        $prefix = (string) config('database.redis.options.prefix', '');
        $cursor = null;
        $deleted = 0;

        do {
            [$cursor, $keys] = $redis->scan($cursor, ['match' => $prefix . $pattern, 'count' => $batch]) ?: [0, []];

            // SCAN returns prefixed keys but del() adds the prefix again, so strip it first.
            $keys = array_map(static fn (string $key): string => Str::after($key, $prefix), $keys);
            $deleted += $keys === [] ? 0 : (int) $redis->del(...$keys);
        } while ((string) $cursor !== '0');

        return $deleted;
    }
}

if (! function_exists('mask_sensitive_data')) {
    /** Replace credentials and personal data with "***" at any depth; keys match on whole snake_case words, so "shipping" is not a "pin". */
    function mask_sensitive_data(array $data): array
    {
        array_walk_recursive($data, static function (mixed &$value, int|string $key): void {
            if (preg_match('/(^|_)(pass|password|pwd|token|secret|otp|pin|cvv|cvc|iban|bic|swift|account_?(no|number)|card|authorization|bearer|jwt|cookie|session|api_?key|private_?key|client_?secret|credentials?|signature|email|phone|mobile|address|postcode|zip|dob|birth|gstin|pan|aadhaar)(_|\d|$)/', Str::snake((string) $key)) === 1) {
                $value = '***';
            }
        });

        return $data;
    }
}

if (! function_exists('app_trace')) {
    /**
     * @author  Rajeev Prakash
     * @purpose The first frame in our own app/ code (throw site first), so an alert points at the line to fix.
     * @return array{file: string, line: ?int, class?: string, function?: string}
     */
    function app_trace(Throwable $exception): array
    {
        $appPath = app_path() . DIRECTORY_SEPARATOR;
        $isOwnCode = static fn (?string $file): bool => $file !== null
            && str_starts_with($file, $appPath)
            && ! str_contains($file, DIRECTORY_SEPARATOR . 'Exceptions' . DIRECTORY_SEPARATOR)
            && ! str_ends_with($file, 'ApiResponses.php');
        $frames = $exception->getTrace();

        if ($isOwnCode($exception->getFile())) {
            return array_filter([
                'file' => Str::after($exception->getFile(), base_path() . DIRECTORY_SEPARATOR),
                'line' => $exception->getLine(),
                'class' => $frames[0]['class'] ?? null,
                'function' => $frames[0]['function'] ?? null,
            ]);
        }

        foreach ($frames as $index => $frame) {
            if ($isOwnCode($frame['file'] ?? null)) {
                return array_filter([
                    'file' => Str::after($frame['file'], base_path() . DIRECTORY_SEPARATOR),
                    'line' => $frame['line'] ?? null,
                    'class' => $frames[$index + 1]['class'] ?? null,
                    'function' => $frames[$index + 1]['function'] ?? null,
                ]);
            }
        }

        return [
            'file' => Str::after($exception->getFile(), base_path() . DIRECTORY_SEPARATOR),
            'line' => $exception->getLine(),
            'class' => $exception::class,
        ];
    }
}
