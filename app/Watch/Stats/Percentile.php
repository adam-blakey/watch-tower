<?php

namespace App\Watch\Stats;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Percentiles worked out by the database, so the pages never load every value in the window to sort it in PHP.
 *
 * The value picked is the one at index floor(p * (n - 1)) of the values sorted ascending, the nearest-rank method the
 * pages have always shown. Needs window functions: SQLite 3.25+, MySQL 8.0+, MariaDB 10.2+ or PostgreSQL.
 */
final class Percentile
{
    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    public static function of(EloquentBuilder|QueryBuilder $query, string $column, int $percent = 95): ?float
    {
        $value = self::ranked($query, $column, [], $percent)->value($column);

        return $value !== null ? (float) $value : null;
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  list<string>  $groups
     * @return array<string, float> keyed by the group's values joined with `|`
     */
    public static function byGroup(EloquentBuilder|QueryBuilder $query, string $column, array $groups, int $percent = 95): array
    {
        $values = [];

        foreach (self::ranked($query, $column, $groups, $percent)->get() as $row) {
            $key = implode('|', array_map(fn (string $group): string => (string) $row->{$group}, $groups));
            $values[$key] = (float) $row->{$column};
        }

        return $values;
    }

    /**
     * One row per group: the group's columns and its percentile value. Integer arithmetic picks the rank, so every
     * database rounds the same way.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  list<string>  $groups
     */
    private static function ranked(EloquentBuilder|QueryBuilder $query, string $column, array $groups, int $percent): QueryBuilder
    {
        $base = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $grammar = $base->getGrammar();
        $partition = $groups === [] ? '' : 'PARTITION BY '.$grammar->columnize($groups).' ';

        $ranked = (clone $base)
            ->reorder()
            ->whereNotNull($column)
            ->select([...$groups, $column])
            ->selectRaw("ROW_NUMBER() OVER ({$partition}ORDER BY {$grammar->wrap($column)}) AS percentile_rank")
            ->selectRaw("COUNT(*) OVER ({$partition}) AS percentile_count");

        return $base->newQuery()
            ->fromSub($ranked, 'ranked')
            ->select([...$groups, $column])
            ->whereRaw("(percentile_rank - 1) * 100 <= (percentile_count - 1) * {$percent}")
            ->whereRaw("percentile_rank * 100 > (percentile_count - 1) * {$percent}");
    }
}
