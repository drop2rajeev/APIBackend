<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Gupta
 *
 * @purpose System-generated public codes: random, unambiguous, unique (soft-deleted rows included), set on create and never changed.
 *
 * @method static void creating(\Closure|string $callback) Eloquent model event of the class using this trait
 * @method static void updating(\Closure|string $callback) Eloquent model event of the class using this trait
 */
trait UniqueCode
{
    /** No 0 / O / 1 / I / L, so a code read aloud or typed is never mistaken. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Call in booted(): ['business_code' => 10]. */
    protected static function lockCodes(array $lengths): void
    {
        static::creating(static function (Model $model) use ($lengths): void {
            foreach ($lengths as $column => $length) {
                $model->{$column} = static::generateUniqueCode($column, $length);
            }
        });
        static::updating(static function (Model $model) use ($lengths): void {
            foreach (array_keys($lengths) as $column) {
                $model->{$column} = $model->getOriginal($column);
            }
        });
    }

    private static function generateUniqueCode(string $column, int $length): string
    {
        /** @var Model $model */
        $model = app(static::class);
        $query = in_array(SoftDeletes::class, class_uses_recursive(static::class), true) ? $model->newQueryWithoutScopes() : $model->newQuery();
        do {
            $characters = array_map(
                static fn (): string => self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)],
                range(1, $length),
            );
            $code = implode('', $characters);
        } while ((clone $query)->where($column, $code)->exists());

        return $code;
    }
}
