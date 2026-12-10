<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Small, rarely changed tables read from Redis (key model:{table}:all, memoised per request), dropped on every save / delete.
 *
 * @method static void saved(\Closure|string $callback) Eloquent model event of the class using this trait
 * @method static void deleted(\Closure|string $callback) Eloquent model event of the class using this trait
 */
trait CachedModel
{
    protected static function bootCachedModel(): void
    {
        static::saved(static fn (): bool => static::flushCache());
        static::deleted(static fn (): bool => static::flushCache());
    }

    /** Every row as real models, in primary-key order. */
    public static function cached(): Collection
    {
        /** @var Model $model */
        $model = app(static::class);
        $rows = Cache::memo()->rememberForever(static::cacheKey(), static function () use ($model): array {
            return $model->newQuery()
                ->orderBy($model->getKeyName())
                ->get()
                ->map->getAttributes()
                ->all();
        });

        return $model->newCollection(array_map(static fn (array $attributes): static => $model->newFromBuilder($attributes), $rows));
    }

    /** Call after a query-builder mass update, which fires no model event. */
    public static function flushCache(): bool
    {
        return Cache::memo()->forget(static::cacheKey());
    }

    private static function cacheKey(): string
    {
        /** @var Model $model */
        $model = app(static::class);

        return 'model:'.$model->getTable().':all';
    }
}
