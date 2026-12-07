<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

/**
 * @author  Rajeev Prakash
 * @purpose Retention cleanups: delete the rows of a query in batches, one DELETE … LIMIT per batch (MySQL natively, pgsql via ctid), so a big backlog never holds a long lock.
 */
trait DeletesInBatches
{
    /** @return int rows deleted */
    protected function deleteInBatches(Builder $query, int $batchSize = 1000): int
    {
        $query->orderBy($query->getModel()->getKeyName());
        $deleted = 0;

        do {
            $batch = (clone $query)->limit($batchSize)->delete();
            $deleted += $batch;
        } while ($batch === $batchSize);

        return $deleted;
    }
}
