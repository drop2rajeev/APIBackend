<?php

declare(strict_types=1);

namespace App\Services;

use App\Traits\UsesHandlers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Parent of every service: $this->authUser, the handlers and shared query helpers.
 */
abstract class BaseService
{
    use UsesHandlers;

    /** Testing only (its route exists only on local / staging): every lock, wait and per-IP count lives in the cache, so emptying it clears them all. */
    public function clearLimits(): bool
    {
        return Cache::flush();
    }

    /** The client this sign-in works in (personal_access_tokens.bound_client_id); null before one is chosen. */
    protected function workplaceClientId(): ?int
    {
        return $this->authUser?->currentAccessToken()?->bound_client_id;
    }

    /** One WHERE per condition (['status' => 'paid', 'total >=' => 100, 'id' => [1, 2] or a subquery, 'type !=' => null]); keys are columns, so write them in code, never from the request. */
    protected function applyFilters(Builder $builder, array $conditions): Builder
    {
        foreach ($conditions as $column => $value) {
            [$column, $operator] = array_pad(array_map(trim(...), explode(' ', (string) $column, 2)), 2, '=');
            $isNegation = in_array($operator, ['!=', '<>'], true);

            // A query as the value is an IN (subquery): one round trip instead of reading the ids first.
            if (is_array($value) || $value instanceof Collection || $value instanceof Builder) {
                $isNegation ? $builder->whereNotIn($column, $value) : $builder->whereIn($column, $value);
            } elseif ($value === null) {
                $isNegation ? $builder->whereNotNull($column) : $builder->whereNull($column);
            } else {
                $builder->where($column, $operator, $value);
            }
        }

        return $builder;
    }
}
