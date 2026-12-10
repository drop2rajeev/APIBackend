<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Paging shared by every list: newest-first cursor pages (logs, ledgers), numbered pages (catalogues) and a from / to day range; never a count(*).
 */
trait PagedQueries
{
    /** Rows on one page of every list. */
    public const PAGE_SIZE = 50;

    /**
     * One page newest first; one extra row tells whether more exist.
     *
     * @return array{0: Collection<int, Model>, 1: int|null} rows and the next before_id
     */
    protected function cursorPage(Builder $query, string $primaryKey): array
    {
        $rows = $query->orderByDesc($primaryKey)->limit(self::PAGE_SIZE + 1)->get();
        $hasMore = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE);

        return [$rows, $hasMore ? $rows->last()->getAttribute($primaryKey) : null];
    }

    /**
     * Page $page of a query that is already ordered; one extra row tells whether a next page exists.
     *
     * @return array{0: Collection<int, Model>, 1: bool} rows and has_more
     */
    protected function numberedPage(Builder $query, int $page): array
    {
        $rows = $query->offset((max($page, 1) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)->get();

        return [$rows->take(self::PAGE_SIZE), $rows->count() > self::PAGE_SIZE];
    }

    /** from / to (whole days, both included) as conditions on a date-time column. */
    protected function dateRange(array $filters, string $column = 'created_at'): array
    {
        return [
            "{$column} >=" => isset($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : null,
            "{$column} <" => isset($filters['to']) ? Carbon::parse($filters['to'])->addDay()->startOfDay() : null,
        ];
    }
}
