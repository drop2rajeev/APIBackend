<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * @author  Rajeev Prakash
 * @purpose On pgsql, match text columns case-insensitively like MySQL: =, != and IN fold to lower(), LIKE becomes ILIKE; non-text and EXCEPT columns stay exact.
 */
final class CaseInsensitiveQueryBuilder extends Builder
{
    /** Case-sensitive columns (hashes, tokens, secrets), matched on the bare name; emails are stored lowercase, so they stay exact and keep their index. */
    private const array EXCEPT = [
        'email',
        'password',
        'token',
        'access_token',
        'refresh_token',
        'push_token',
        'secret',
        'signature',
        'hash',
        'uuid',
        // Hot framework lookups (sessions.id, cache.key, jobs.queue, oauth ids, config keys) must keep their index.
        'id',
        'key',
        'queue',
        'client_id',
        'config_key',
    ];

    /** pgsql type_name values lower() / ILIKE accept; ints, bools, dates, uuids and json stay exact. */
    private const array TEXT_TYPES = ['varchar', 'text', 'bpchar', 'char', 'citext', 'name'];

    /** @var array<string, array<string, string>> table => [column => type_name]; schema, not request state, so sharing across Octane requests is safe. */
    private static array $columnTypes = [];

    /** Install once from AppServiceProvider::register(), before any connection opens; reaches Eloquent, relations and DB::table() alike. */
    public static function install(): void
    {
        if (! config('database.case_insensitive', true)) {
            return;
        }

        Connection::resolverFor('pgsql', static fn ($pdo, $database, $prefix, $config): PostgresConnection => new class($pdo, $database, $prefix, $config) extends PostgresConnection
        {
            public function query(): CaseInsensitiveQueryBuilder
            {
                return new CaseInsensitiveQueryBuilder($this, $this->getQueryGrammar(), $this->getPostProcessor());
            }
        });
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        // Captured before normalising: func_get_args() would report the rewritten values afterwards.
        $original = func_get_args();

        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        if (is_string($column) && is_string($operator) && $this->isFoldableValue($value) && $this->isFoldableColumn($column)) {
            $operator = strtolower($operator);

            if (in_array($operator, ['=', '!=', '<>'], true)) {
                return parent::where($this->lower($column), $operator, mb_strtolower((string) $value), $boolean);
            }

            if (in_array($operator, ['like', 'not like'], true)) {
                return parent::where($column, $operator === 'like' ? 'ilike' : 'not ilike', $value, $boolean);
            }
        }

        return parent::where(...$original);
    }

    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if (is_string($column) && is_array($values) && $values !== []
            && array_all($values, fn ($value): bool => $this->isFoldableValue($value))
            && $this->isFoldableColumn($column)) {
            return parent::whereIn($this->lower($column), array_map(static fn ($value): string => mb_strtolower((string) $value), $values), $boolean, $not);
        }

        return parent::whereIn($column, $values, $boolean, $not);
    }

    /** lower() on the column, wrapped by the grammar so a qualified name stays quoted correctly. */
    private function lower(string $column): Expression
    {
        return $this->raw(sprintf('lower(%s)', $this->grammar->wrap($column)));
    }

    /** A non-numeric string; numeric strings stay exact, as Postgres has no lower(integer). */
    private function isFoldableValue(mixed $value): bool
    {
        return is_string($value) && ! is_numeric($value);
    }

    private function isFoldableColumn(string $column): bool
    {
        $connection = $this->getConnection();

        // Raw expressions and sub-selects are not column names; never rewrite them.
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql' || str_contains($column, '(') || str_contains($column, ' ')) {
            return false;
        }

        $parts = explode('.', $column);
        $bare = mb_strtolower((string) array_pop($parts));

        if (in_array($bare, self::EXCEPT, true)) {
            return false;
        }

        $table = $parts !== [] ? (string) array_pop($parts) : (is_string($this->from) ? (string) preg_split('/\s+/', trim($this->from))[0] : null);

        // The real guard: only text columns have lower(); folding an int/bool/date/json column would error.
        return $table !== null && in_array($this->columnTypesFor($connection, $table)[$bare] ?? null, self::TEXT_TYPES, true);
    }

    /** Column → type map per table, read once per worker; an unreadable table caches empty, so nothing on it folds. */
    private function columnTypesFor(Connection $connection, string $table): array
    {
        if (array_key_exists($table, self::$columnTypes)) {
            return self::$columnTypes[$table];
        }

        $map = [];

        try {
            foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
                $map[mb_strtolower((string) $column['name'])] = mb_strtolower((string) ($column['type_name'] ?? ''));
            }
        } catch (Throwable) {
            // Unknown table, alias or no permission: leave it exact.
        }

        return self::$columnTypes[$table] = $map;
    }
}
