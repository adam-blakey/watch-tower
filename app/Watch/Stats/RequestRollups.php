<?php

namespace App\Watch\Stats;

use App\Models\MaintenanceRun;
use App\Models\Metric;
use App\Models\Project;
use App\Models\Trace;
use App\Watch\Databases;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Hourly rollups of each environment's requests in `metrics`, so the week and month charts read a row per hour
 * instead of every request.
 *
 * `php artisan watch:rollup` writes them for requests before the time it started. The pages read the rollups up to
 * that time and the few requests since then directly, so their totals stay exact. Percentiles come from a histogram of
 * durations, accurate to about 1%.
 */
final class RequestRollups
{
    public const LEVEL = 'hour';

    /**
     * Each histogram bin is this much wider than the one below it. Its middle is within 1% of every duration in it.
     */
    private const GAMMA = 1.02;

    /**
     * Roll up a project's requests in its live environments, an hour at a time, from the hour of `$from` up to
     * `$until`. Requests at or after `$until` are left for the next run. Each hour covered is written afresh.
     *
     * @return int rows written
     */
    public static function rollUp(Project $project, CarbonImmutable $from, CarbonImmutable $until): int
    {
        $environmentIds = $project->environments->pluck('id')->all();
        $written = 0;

        for ($hour = $from->startOfHour(); $hour < $until; $hour = $hour->addHour()) {
            $traces = Trace::query()
                ->excludingStubs()
                ->where('project_id', $project->id)
                ->whereIn('environment_id', $environmentIds)
                ->where('occurred_at', '>=', $hour)
                ->where('occurred_at', '<', $hour->addHour()->min($until));

            $rows = [];
            foreach (self::tally($traces, 'environment_id') as $environmentId => $part) {
                $rows[] = [
                    'project_id' => $project->id,
                    'environment_id' => $environmentId,
                    'period_start' => $hour,
                    'period_end' => $hour->addHour(),
                    'aggregation_level' => self::LEVEL,
                    'requests_count' => $part['requests'],
                    'success_count' => $part['successes'],
                    'errors_count' => $part['errors'],
                    'server_errors_count' => $part['server_errors'],
                    'duration_count' => $part['duration_count'],
                    'duration_sum_ms' => $part['duration_sum'],
                    'min_response_time_ms' => $part['min'],
                    'max_response_time_ms' => $part['max'],
                    'avg_response_time_ms' => $part['duration_count'] > 0 ? round($part['duration_sum'] / $part['duration_count'], 2) : null,
                    'p50_response_time_ms' => self::percentile($part['histogram'], 50),
                    'p95_response_time_ms' => self::percentile($part['histogram'], 95),
                    'p99_response_time_ms' => self::percentile($part['histogram'], 99),
                    'response_time_histogram' => json_encode($part['histogram'], JSON_FORCE_OBJECT),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::connection(Databases::TELEMETRY)->transaction(function () use ($project, $hour, $rows): void {
                Metric::query()
                    ->where('project_id', $project->id)
                    ->where('aggregation_level', self::LEVEL)
                    ->where('period_start', $hour)
                    ->delete();

                Metric::query()->insert($rows);
            });

            $written += count($rows);
        }

        return $written;
    }

    /**
     * Request totals, durations and chart buckets from the rollups, plus the requests since the last rollup. Null when
     * the rollups cannot answer: the range does not start on the hour, its buckets are not whole hours, or no rollup
     * has run since the range began. The caller then reads the requests themselves.
     *
     * @return array{
     *   totals: array{total:int, success:int, client_error:int, server_error:int},
     *   duration: array{min_ms:int|null, max_ms:int|null, avg_ms:float|null, p95_ms:float|null, p99_ms:float|null},
     *   buckets: list<array{bucket:string, success:int, client_error:int, server_error:int, avg_duration:float|null, p95_duration:float|null}>
     * }|null
     */
    public static function summary(Project $project, TimeRange $range, EnvironmentFilter $environments): ?array
    {
        $rolledUpUntil = MaintenanceRun::query()->find(MaintenanceRun::TASK_ROLLUP)?->started_at;

        if ($rolledUpUntil === null
            || $rolledUpUntil <= $range->from
            || ! $range->from->equalTo($range->from->startOfHour())
            || TimeSeries::bucketSeconds($range) % 3600 !== 0) {
            return null;
        }

        $labels = TimeSeries::labels($range);
        $buckets = array_fill(0, count($labels), self::emptyPart());

        $metrics = Metric::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->where('aggregation_level', self::LEVEL)
            ->where('period_start', '>=', $range->from)
            ->where('period_start', '<', $rolledUpUntil)
            ->get();

        foreach ($metrics as $metric) {
            $index = TimeSeries::bucketIndex($range, $metric->period_start);
            $buckets[$index] = self::merge($buckets[$index], [
                'requests' => $metric->requests_count,
                'successes' => $metric->success_count,
                'errors' => $metric->errors_count,
                'server_errors' => $metric->server_errors_count,
                'duration_count' => $metric->duration_count,
                'duration_sum' => $metric->duration_sum_ms,
                'min' => $metric->min_response_time_ms,
                'max' => $metric->max_response_time_ms,
                'histogram' => $metric->response_time_histogram ?? [],
            ]);
        }

        $sinceRollup = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->where('occurred_at', '>=', $rolledUpUntil)
            ->where('occurred_at', '<=', $range->to);

        foreach (self::tally(TimeSeries::bucketed($sinceRollup, $range, ['status_code', 'duration_ms']), 'bucket') as $index => $part) {
            $buckets[$index] = self::merge($buckets[$index], $part);
        }

        $total = array_reduce($buckets, self::merge(...), self::emptyPart());

        return [
            'totals' => [
                'total' => $total['requests'],
                ...self::counts($total),
                // As on the raw path, the totals leave out requests without a status code, and the charts count them as successes.
                'success' => $total['successes'],
            ],
            'duration' => [
                'min_ms' => $total['min'],
                'max_ms' => $total['max'],
                'avg_ms' => self::average($total),
                'p95_ms' => self::percentile($total['histogram'], 95),
                'p99_ms' => self::percentile($total['histogram'], 99),
            ],
            'buckets' => array_map(fn (string $label, array $part): array => [
                'bucket' => $label,
                ...self::counts($part),
                'avg_duration' => self::average($part),
                'p95_duration' => self::percentile($part['histogram'], 95),
            ], $labels, $buckets),
        ];
    }

    /**
     * The middle of the histogram bin a duration falls in, rounded to the millisecond. Up to 50ms every millisecond has
     * a bin of its own, so short durations stay exact.
     */
    public static function bin(int $milliseconds): int
    {
        if ($milliseconds <= 0) {
            return 0;
        }

        $index = (int) ceil(log($milliseconds) / log(self::GAMMA));

        return (int) round(2 * self::GAMMA ** $index / (self::GAMMA + 1));
    }

    /**
     * The percentile of a histogram by the nearest-rank method the pages use for raw requests: the value at index
     * floor(p * (n - 1)) of the sorted values.
     *
     * @param  array<int, int>  $histogram
     */
    public static function percentile(array $histogram, int $percent): ?float
    {
        $count = array_sum($histogram);

        if ($count === 0) {
            return null;
        }

        ksort($histogram);
        $rank = intdiv($percent * ($count - 1), 100);
        $seen = 0;

        foreach ($histogram as $milliseconds => $requests) {
            $seen += $requests;

            if ($seen > $rank) {
                return (float) $milliseconds;
            }
        }

        return null;
    }

    /**
     * Counts, duration totals and a duration histogram of requests, per value of `$group`.
     *
     * @param  EloquentBuilder<Trace>|QueryBuilder  $query
     * @return array<string, array{requests:int, successes:int, errors:int, server_errors:int, duration_count:int, duration_sum:int, min:int|null, max:int|null, histogram:array<int, int>}>
     */
    private static function tally(EloquentBuilder|QueryBuilder $query, string $group): array
    {
        $query = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $parts = [];

        $totals = (clone $query)
            ->select($group)
            ->selectRaw('COUNT(*) AS requests')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS successes')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) AS errors')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_errors')
            ->selectRaw('COUNT(duration_ms) AS duration_count')
            ->selectRaw('SUM(duration_ms) AS duration_sum')
            ->selectRaw('MIN(duration_ms) AS min_duration')
            ->selectRaw('MAX(duration_ms) AS max_duration')
            ->groupBy($group)
            ->get();

        foreach ($totals as $row) {
            $parts[(string) $row->{$group}] = [
                'requests' => (int) $row->requests,
                'successes' => (int) $row->successes,
                'errors' => (int) $row->errors,
                'server_errors' => (int) $row->server_errors,
                'duration_count' => (int) $row->duration_count,
                'duration_sum' => (int) $row->duration_sum,
                'min' => $row->min_duration !== null ? (int) $row->min_duration : null,
                'max' => $row->max_duration !== null ? (int) $row->max_duration : null,
                'histogram' => [],
            ];
        }

        $durations = (clone $query)
            ->whereNotNull('duration_ms')
            ->select($group, 'duration_ms')
            ->selectRaw('COUNT(*) AS requests')
            ->groupBy($group, 'duration_ms')
            ->get();

        foreach ($durations as $row) {
            $bin = self::bin((int) $row->duration_ms);
            $histogram = &$parts[(string) $row->{$group}]['histogram'];
            $histogram[$bin] = ($histogram[$bin] ?? 0) + (int) $row->requests;
            unset($histogram);
        }

        return $parts;
    }

    /**
     * @return array{requests:int, successes:int, errors:int, server_errors:int, duration_count:int, duration_sum:int, min:int|null, max:int|null, histogram:array<int, int>}
     */
    private static function emptyPart(): array
    {
        return ['requests' => 0, 'successes' => 0, 'errors' => 0, 'server_errors' => 0, 'duration_count' => 0, 'duration_sum' => 0, 'min' => null, 'max' => null, 'histogram' => []];
    }

    /**
     * @param  array{requests:int, successes:int, errors:int, server_errors:int, duration_count:int, duration_sum:int, min:int|null, max:int|null, histogram:array<int, int>}  $into
     * @param  array{requests:int, successes:int, errors:int, server_errors:int, duration_count:int, duration_sum:int, min:int|null, max:int|null, histogram:array<int, int>}  $part
     * @return array{requests:int, successes:int, errors:int, server_errors:int, duration_count:int, duration_sum:int, min:int|null, max:int|null, histogram:array<int, int>}
     */
    private static function merge(array $into, array $part): array
    {
        foreach ($part['histogram'] as $milliseconds => $requests) {
            $into['histogram'][$milliseconds] = ($into['histogram'][$milliseconds] ?? 0) + $requests;
        }

        return [
            'requests' => $into['requests'] + $part['requests'],
            'successes' => $into['successes'] + $part['successes'],
            'errors' => $into['errors'] + $part['errors'],
            'server_errors' => $into['server_errors'] + $part['server_errors'],
            'duration_count' => $into['duration_count'] + $part['duration_count'],
            'duration_sum' => $into['duration_sum'] + $part['duration_sum'],
            'min' => $part['min'] === null ? $into['min'] : min($into['min'] ?? $part['min'], $part['min']),
            'max' => $part['max'] === null ? $into['max'] : max($into['max'] ?? $part['max'], $part['max']),
            'histogram' => $into['histogram'],
        ];
    }

    /**
     * The status classes of a chart bucket, where a request without a status code counts as a success.
     *
     * @param  array{requests:int, successes:int, errors:int, server_errors:int}  $part
     * @return array{success:int, client_error:int, server_error:int}
     */
    private static function counts(array $part): array
    {
        return [
            'success' => $part['requests'] - $part['errors'],
            'client_error' => $part['errors'] - $part['server_errors'],
            'server_error' => $part['server_errors'],
        ];
    }

    /**
     * @param  array{duration_count:int, duration_sum:int}  $part
     */
    private static function average(array $part): ?float
    {
        return $part['duration_count'] > 0 ? $part['duration_sum'] / $part['duration_count'] : null;
    }
}
