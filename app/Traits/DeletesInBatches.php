<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Delete matching rows in batches, one DELETE … LIMIT per batch, so a big purge never locks the table or selects ids first.
 */
trait DeletesInBatches
{
    protected function deleteInBatches(Builder $query, int $batchSize = 1000): int
    {
        $driver = $query->getConnection()->getDriverName();
        // PostgreSQL / SQLite have no DELETE … LIMIT: each batch targets its rows by the physical row id instead.
        $rowKey = match ($driver) {
            'pgsql' => 'ctid',
            'sqlite' => 'rowid',
            default => null,
        };
        $total = 0;

        do {
            $deleted = $rowKey === null
                ? (clone $query)->limit($batchSize)->delete()
                : $query->getModel()->newQuery()->whereIn($rowKey, (clone $query)->select($rowKey)->limit($batchSize)->toBase())->delete();
            $total += $deleted;
        } while ($deleted === $batchSize);

        return $total;
    }
}
