<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Fills created_by / updated_by with the signed-in admin or user id; without one the Automated System (id 1, the column default).
 *
 * @method static void creating(\Closure|string $callback) Eloquent model event of the class using this trait
 * @method static void updating(\Closure|string $callback) Eloquent model event of the class using this trait
 */
trait RecordsAuthor
{
    protected static function bootRecordsAuthor(): void
    {
        static::creating(static function (Model $model): void {
            $currentAuthorId = static::currentAuthorId();
            $model->created_by ??= $currentAuthorId;
            $model->updated_by ??= $currentAuthorId;
        });
        static::updating(static function (Model $model): void {
            $model->updated_by = static::currentAuthorId();
        });
    }

    /** Admins and users both keep their System account at id 1, so one fallback serves either table. */
    private static function currentAuthorId(): int
    {
        $guard = auth('sanctum');

        return $guard->hasUser() ? (int) $guard->id() : User::AUTOMATED_SYSTEM_ID;
    }
}
