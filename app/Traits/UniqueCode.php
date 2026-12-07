<?php

declare(strict_types=1);

namespace App\Traits;

use LogicException;

/**
 * @author  Rajeev Prakash
 * @purpose System-generated public codes (referral, business): random, unambiguous, never reused (soft-deleted rows count), never changed once set.
 */
trait UniqueCode
{
    /** No 0/O/1/I/L, so a code read aloud or typed is never mistaken. */
    public const string CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function newUniqueCode(string $column, int $length): string
    {
        $last = strlen(self::CODE_ALPHABET) - 1;
        do {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $last)];
            }
        } while (static::query()->withoutGlobalScopes()->where($column, $code)->exists());

        return $code;
    }

    /** Typed codes are matched in upper case without spaces. */
    public static function normalizeCode(?string $code): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', (string) $code));
    }

    /** Called from the model's booted(): generates each column on create and refuses any later change. */
    protected static function lockCodes(array $lengths): void
    {
        static::creating(static function (self $model) use ($lengths): void {
            foreach ($lengths as $column => $length) {
                $model->{$column} ??= self::newUniqueCode($column, $length);
            }
        });
        static::updating(static function (self $model) use ($lengths): void {
            foreach (array_keys($lengths) as $column) {
                if ($model->isDirty($column)) {
                    throw new LogicException("{$column} is system-generated and never changes.");
                }
            }
        });
    }
}
