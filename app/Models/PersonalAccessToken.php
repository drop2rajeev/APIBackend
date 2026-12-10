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

    protected $casts = [
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'bound_client_id' => 'integer',
    ];

    protected $fillable = [
        'name',
        'token',
        'abilities',
        'last_used_at',
        'expires_at',
        'device_id',
        'device_type',
        'device_name',
        'push_token',
        'bound_client_id',
    ];

    /** Sanctum saves last_used_at on every request; skipped when it would move by less than LAST_USED_MINUTES, or on a refresh token (its one use deletes it). */
    public function save(array $options = []): bool
    {
        $lastUsedAt = $this->getOriginal('last_used_at');

        $onlyLastUsedChanged = $this->exists && array_keys($this->getDirty()) === ['last_used_at'];
        $usedRecently = $lastUsedAt !== null && $lastUsedAt->gt(now()->subMinutes(self::LAST_USED_MINUTES));

        if ($onlyLastUsedChanged && ($usedRecently || $this->isRefreshToken())) {
            return true;
        }

        return parent::save($options);
    }

    private function isRefreshToken(): bool
    {
        return str_ends_with((string) ($this->abilities[0] ?? ''), '-refresh');
    }
}
