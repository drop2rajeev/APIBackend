<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\CachedModel;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose Application settings stored in the DB, served from the cache by CachedModel (V3 SystemConfig); never secrets — those live in .env, read through config/services.php.
 */
class SystemConfig extends Model
{
    use CachedModel;

    /** @var string */
    protected $primaryKey = 'config_id';

    protected $guarded = ['config_id'];

    /** The whole row as an array (config_value decoded); $fresh reads the DB instead of the cache. Empty array when the key does not exist. */
    public static function getValue(string $key, bool $fresh = false): array
    {
        $config = $fresh ? self::query()->where('config_key', $key)->first() : self::cached()->firstWhere('config_key', $key);

        return $config?->toArray() ?? [];
    }

    /** One value inside a config by dot path, e.g. SystemConfig::setting('LOGIN', 'google.enabled', false). */
    public static function setting(string $key, ?string $path = null, mixed $default = null): mixed
    {
        $value = self::cached()->firstWhere('config_key', $key)?->config_value;

        return $path === null ? ($value ?? $default) : data_get($value, $path, $default);
    }

    /** Create or update a config; a null argument leaves that field as it is. */
    public static function setValue(string $key, ?array $value = null, ?string $description = null, ?bool $isSystem = null, ?int $adminId = null): self
    {
        $config = self::query()->firstOrNew(['config_key' => $key]);
        $config->fill(array_filter([
            'config_value' => $value ?? ($config->exists ? null : []),
            'description' => $description,
            'is_system' => $isSystem,
            ($config->exists ? 'updated_by' : 'created_by') => $adminId,
        ], static fn ($field): bool => $field !== null))->save();

        return $config;
    }

    /** Re-read the configs into the cache after a manual SQL change. */
    public static function refreshConfig(string $key): array
    {
        self::flushCache();

        return self::getValue($key);
    }

    protected function casts(): array
    {
        return ['config_value' => 'array', 'is_system' => 'boolean'];
    }
}
