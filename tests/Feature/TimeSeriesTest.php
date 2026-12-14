<?php

use App\Models\Project;
use App\Models\Trace;
use App\Watch\Stats\Percentile;
use App\Watch\Stats\TimeRange;
use App\Watch\Stats\TimeSeries;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->project = Project::factory()->create();
    $this->from = CarbonImmutable::parse('2026-01-01 00:00:00');
    // An hour and 30 seconds: one-minute buckets with 30 seconds left over, which belong to the last bucket.
    $this->range = new TimeRange($this->from, $this->from->addSeconds(3630), '1h');

    $this->trace = fn (int $seconds, ?int $statusCode, ?int $durationMs, string $uri = '/orders') => Trace::factory()->create([
        'project_id' => $this->project->id,
        'method' => 'GET',
        'uri' => $uri,
        'status_code' => $statusCode,
        'duration_ms' => $durationMs,
        'occurred_at' => $this->from->addSeconds($seconds),
    ]);
    $this->query = fn () => Trace::query()
        ->where('project_id', $this->project->id)
        ->whereBetween('occurred_at', [$this->range->from, $this->range->to]);
});

it('groups rows into buckets in the database', function () {
    ($this->trace)(0, 200, 10);
    ($this->trace)(59, 500, 30);
    ($this->trace)(60, 404, 100);
    ($this->trace)(3599, 200, 7);
    ($this->trace)(3630, 200, 9);

    $buckets = TimeSeries::buckets(($this->query)(), $this->range, [
        'total' => 'COUNT(*)',
        'server_error' => 'SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END)',
    ], 'duration_ms');

    expect($buckets)->toHaveCount(TimeSeries::BUCKET_COUNT)
        ->and($buckets[0])->toBe([
            'bucket' => $this->from->toIso8601String(),
            'total' => 2,
            'server_error' => 1,
            'avg_duration' => 20.0,
            'p95_duration' => 10.0,
        ])
        ->and($buckets[1])->toMatchArray(['bucket' => $this->from->addMinute()->toIso8601String(), 'total' => 1, 'p95_duration' => 100.0])
        ->and($buckets[2])->toMatchArray(['total' => 0, 'server_error' => 0, 'avg_duration' => null, 'p95_duration' => null])
        ->and($buckets[59])->toMatchArray(['total' => 2, 'avg_duration' => 8.0, 'p95_duration' => 7.0]);
});

it('picks the nearest-rank percentile the pages have always shown', function (int $count, int $percent, float $expected) {
    foreach (range(1, $count) as $durationMs) {
        ($this->trace)(0, 200, $durationMs);
    }
    ($this->trace)(0, 200, null);

    expect(Percentile::of(($this->query)(), 'duration_ms', $percent))->toBe($expected);
})->with([
    'one value' => [1, 95, 1.0],
    'ten values' => [10, 95, 9.0],
    'twenty-one values' => [21, 95, 20.0],
    'a hundred values, p99' => [100, 99, 99.0],
]);

it('works out a percentile for each group', function () {
    foreach ([5, 1, 3] as $durationMs) {
        ($this->trace)(0, 200, $durationMs, '/a');
    }
    ($this->trace)(0, 200, 42, '/b');

    expect(Percentile::byGroup(($this->query)(), 'duration_ms', ['method', 'uri']))
        ->toEqual(['GET|/a' => 3.0, 'GET|/b' => 42.0]);
});

it('has no percentile without values', function () {
    ($this->trace)(0, 200, null);

    expect(Percentile::of(($this->query)(), 'duration_ms'))->toBeNull();
});
