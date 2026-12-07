<?php

declare(strict_types=1);

namespace App\Traits;

use ArrayObject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * @author  Rajeev Prakash
 * @purpose Small, rarely changed tables served from the cache as real models (Model::cached()); dropped on every model write — call flushCache() after a query-builder mass update.
 */
trait CachedModel
{
    public static function bootCachedModel(): void
    {
        foreach (['saved', 'deleted', 'restored'] as $event) {
            if (method_exists(static::class, $event)) {
                static::$event(static fn () => static::flushCache());
            }
        }
    }

    /** Every row of cachedQuery(): one cache read and one hydrate per request, the DB only after a change or when the TTL ends. */
    public static function cached(): Collection
    {
        return self::requestModels()[static::cacheKey()] ??= static::hydrate(
            // Plain row arrays go into the cache, never PHP objects (cache.serializable_classes = false).
            Cache::store(static::cacheStore())->remember(static::cacheKey(), static::cacheTtl(), static fn (): array => static::cachedQuery()
                ->toBase()->get()->map(static fn (object $row): array => (array) $row)->all()),
        );
    }

    public static function flushCache(): void
    {
        unset(self::requestModels()[static::cacheKey()]);
        Cache::store(static::cacheStore())->forget(static::cacheKey());
    }

    /** Models built this request; a scoped binding, so Octane and queue workers start each request / job empty. */
    private static function requestModels(): ArrayObject
    {
        if (! app()->bound('cached-models')) {
            app()->scoped('cached-models', static fn (): ArrayObject => new ArrayObject());
        }

        return app('cached-models');
    }

    /** model:{table}:all, following the redis_key() naming of the key registry. */
    public static function cacheKey(): string
    {
        return redis_key('model', (new static())->getTable(), 'all');
    }

    protected static function cacheTtl(): int
    {
        return 86400;
    }

    protected static function cacheStore(): ?string
    {
        return null;
    }

    protected static function cachedQuery(): Builder
    {
        return static::query();
    }
}
