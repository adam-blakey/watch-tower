<?php

namespace App\Watch\Stats;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * Splits a time range into equal buckets for the charts and lets the database group the rows into them, so a page
 * reads one row per bucket instead of every row in the range.
 */
final class TimeSeries
{
    public const BUCKET_COUNT = 60;

    /**
     * One entry per bucket, oldest first: its start time, each of the given aggregates as an integer and, when a
     * duration column is given, the bucket's average and p95 of it.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query  the rows to chart, already limited to the range
     * @param  array<string, string>  $aggregates  output key => SQL aggregate, such as `SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END)`
     * @return list<array<string, mixed>>
     */
    public static function buckets(EloquentBuilder|QueryBuilder $query, TimeRange $range, array $aggregates, ?string $durationColumn = null, string $timeColumn = 'occurred_at'): array
    {
        $base = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $grammar = $base->getGrammar();
        [$bucketSql, $bindings] = self::bucketExpression($base, $range, $timeColumn);

        $aggregated = (clone $base)->reorder()->select([])->selectRaw("{$bucketSql} AS bucket", $bindings);
        foreach ($aggregates as $key => $sql) {
            $aggregated->selectRaw("{$sql} AS {$grammar->wrap($key)}");
        }
        if ($durationColumn !== null) {
            $aggregated->selectRaw("AVG({$grammar->wrap($durationColumn)}) AS avg_duration");
        }
        $rows = $aggregated->groupBy('bucket')->get()->keyBy('bucket');

        $p95 = $durationColumn === null
            ? []
            : Percentile::byGroup(self::bucketed($base, $range, [$durationColumn], $timeColumn), $durationColumn, ['bucket']);

        return array_map(function (string $label, int $index) use ($rows, $aggregates, $durationColumn, $p95): array {
            $row = $rows->get($index);
            $bucket = ['bucket' => $label];

            foreach (array_keys($aggregates) as $key) {
                $bucket[$key] = (int) ($row?->{$key} ?? 0);
            }

            if ($durationColumn !== null) {
                $bucket['avg_duration'] = $row?->avg_duration !== null ? (float) $row->avg_duration : null;
                $bucket['p95_duration'] = $p95[(string) $index] ?? null;
            }

            return $bucket;
        }, self::labels($range), range(0, self::BUCKET_COUNT - 1));
    }

    /**
     * The given columns of each row with the index of the bucket it falls in as `bucket`, as a derived table to group
     * or rank further.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  list<string>  $columns
     */
    public static function bucketed(EloquentBuilder|QueryBuilder $query, TimeRange $range, array $columns, string $timeColumn = 'occurred_at'): QueryBuilder
    {
        $base = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        [$bucketSql, $bindings] = self::bucketExpression($base, $range, $timeColumn);

        return $base->newQuery()->fromSub(
            (clone $base)->reorder()->select($columns)->selectRaw("{$bucketSql} AS bucket", $bindings),
            'series',
        );
    }

    /**
     * The start time of each bucket, as ISO 8601.
     *
     * @return list<string>
     */
    private static function labels(TimeRange $range): array
    {
        $start = $range->from->getTimestamp();
        $seconds = self::bucketSeconds($range);

        return array_map(
            fn (int $index): string => CarbonImmutable::createFromTimestamp($start + $index * $seconds)->toIso8601String(),
            range(0, self::BUCKET_COUNT - 1),
        );
    }

    private static function bucketSeconds(TimeRange $range): int
    {
        return max(1, intdiv(max(1, (int) $range->from->diffInSeconds($range->to)), self::BUCKET_COUNT));
    }

    /**
     * SQL for the bucket a row falls in: whole seconds since the range start divided by the bucket length, with the
     * few seconds left over at the end of the range folded into the last bucket.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private static function bucketExpression(QueryBuilder $query, TimeRange $range, string $timeColumn): array
    {
        $column = $query->getGrammar()->wrap($timeColumn);
        $seconds = self::bucketSeconds($range);
        $last = self::BUCKET_COUNT - 1;

        $index = match ($query->getConnection()->getDriverName()) {
            'sqlite' => "((strftime('%s', {$column}) - strftime('%s', ?)) / {$seconds})",
            'mysql', 'mariadb' => "(TIMESTAMPDIFF(SECOND, ?, {$column}) DIV {$seconds})",
            'pgsql' => "CAST(FLOOR(EXTRACT(EPOCH FROM ({$column} - CAST(? AS timestamp))) / {$seconds}) AS integer)",
            default => throw new LogicException('Time series need SQLite, MySQL, MariaDB or PostgreSQL.'),
        };

        return ["CASE WHEN {$index} > {$last} THEN {$last} ELSE {$index} END", [$range->from, $range->from]];
    }
}
