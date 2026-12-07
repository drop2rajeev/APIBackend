<?php

declare(strict_types=1);

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Sanctum sign-in row with its device; last_used_at is written at most every LAST_USED_MINUTES, not on every request.
 */
class PersonalAccessToken extends SanctumToken
{
    public const LAST_USED_MINUTES = 5;

    protected $fillable = ['name', 'token', 'abilities', 'expires_at', 'device_id', 'device_type', 'device_name', 'push_token'];

    /** Sanctum saves last_used_at on every request; a save that would only move it by less than LAST_USED_MINUTES is skipped. */
    public function save(array $options = []): bool
    {
        $lastUsedAt = $this->getOriginal('last_used_at');

        $onlyLastUsedChanged = $this->exists && array_keys($this->getDirty()) === ['last_used_at'];
        $usedRecently = $lastUsedAt !== null && $lastUsedAt->gt(now()->subMinutes(self::LAST_USED_MINUTES));

        if ($onlyLastUsedChanged && $usedRecently) {
            return true;
        }

        return parent::save($options);
    }
}
