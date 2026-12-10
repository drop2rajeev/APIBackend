<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Shared by the insert-only log tables (z_application_logs, z_<module>_logs): secrets stripped before a row is written, and the daily retention clean-up.
 *
 * @method static Builder query() Eloquent query of the model using this trait
 */
trait AuditTrail
{
    /** Rows past the retention window, in batches; the daily schedule calls it. */
    public static function clearExpired(): int
    {
        return static::deleteExpired(static::query());
    }

    /** One batched DELETE on the indexed created_at of the table the query reads. */
    protected static function deleteExpired(Builder $query): int
    {
        $retentionDays = (int) config('services.audit_log.retention_days', 365);

        return deleteInBatches($query->where('created_at', '<', now()->subDays($retentionDays)));
    }

    /** Keys never stored, at any depth, whatever a caller passes; matched on the snake_case lowercase key. */
    protected static function withoutSecrets(array $values): array
    {
        $secretKey = '/(^|_)(password|token|secret|otp|code|state|key|credentials?|authorization)(_|$)/';
        // Public codes the "code" word would catch: the state of an address, a currency, an HSN, a business.
        $publicCode = '/(state|currency|country|hsn|business)_code$/';
        $kept = [];

        foreach ($values as $key => $value) {
            $snakeKey = is_string($key) ? strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key)) : '';

            $isSecret = $snakeKey !== ''
                && preg_match($secretKey, $snakeKey) === 1
                && preg_match($publicCode, $snakeKey) === 0;

            if ($isSecret) {
                continue;
            }

            $kept[$key] = is_array($value) ? static::withoutSecrets($value) : $value;
        }

        return $kept;
    }
}
