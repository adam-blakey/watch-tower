<?php

use App\Models\Environment;
use App\Models\MaintenanceRun;
use App\Models\Metric;
use App\Models\Project;
use App\Models\Trace;
use App\Watch\Stats\DashboardStats;
use App\Watch\Stats\EnvironmentFilter;
use App\Watch\Stats\RequestRollups;
use App\Watch\Stats\RequestStats;
use App\Watch\Stats\TimeRange;
use App\Watch\Stats\TimeSeries;
use Illuminate\Support\Arr;

beforeEach(function () {
    $this->travelTo('2026-06-10 12:34:56');

    $this->project = Project::factory()->create();
    $this->production = $this->project->environments()->sole();
    $this->staging = Environment::factory()->for($this->project)->create(['slug' => 'staging']);

    $this->trace = fn (string $ago, ?int $statusCode, ?int $durationMs, ?Environment $environment = null) => Trace::factory()->create([
        'project_id' => $this->project->id,
        'environment_id' => ($environment ?? $this->production)->id,
        'status_code' => $statusCode,
        'duration_ms' => $durationMs,
        'occurred_at' => now()->sub($ago),
    ]);

    $this->rawSummary = function (TimeRange $range, EnvironmentFilter $environments) {
        $run = MaintenanceRun::query()->find(MaintenanceRun::TASK_ROLLUP);
        $run?->delete();
        $summary = (new RequestStats)->summary($this->project, $range, $environments);
        $run?->replicate()->forceFill(['task' => MaintenanceRun::TASK_ROLLUP])->save();

        return $summary;
    };

    // MySQL returns AVG as a decimal with four places; the rollups divide exactly.
    $this->rounded = fn (mixed $value): mixed => match (true) {
        is_array($value) => array_map($this->rounded, $value),
        is_float($value) => round($value, 3),
        default => $value,
    };
});

it('rolls requests up per environment and hour', function () {
    ($this->trace)('2 hours', 200, 10);
    ($this->trace)('2 hours', 404, 30);
    ($this->trace)('2 hours', 503, null);
    ($this->trace)('2 hours', 200, 20, $this->staging);
    ($this->trace)('3 days', 200, 7);
    Trace::factory()->create(['project_id' => $this->project->id, 'environment_id' => $this->production->id, 'is_stub' => true, 'occurred_at' => now()->subHours(2)]);

    $this->artisan('watch:rollup')->assertSuccessful();

    expect(Metric::query()->count())->toBe(3)
        ->and(MaintenanceRun::query()->find(MaintenanceRun::TASK_ROLLUP)->started_at->equalTo(now()))->toBeTrue();

    $production = Metric::query()
        ->where('environment_id', $this->production->id)
        ->where('period_start', now()->subHours(2)->startOfHour())
        ->sole();

    expect($production)
        ->aggregation_level->toBe('hour')
        ->requests_count->toBe(3)
        ->errors_count->toBe(2)
        ->success_count->toBe(1)
        ->server_errors_count->toBe(1)
        ->duration_count->toBe(2)
        ->duration_sum_ms->toBe(40)
        ->min_response_time_ms->toBe(10)
        ->max_response_time_ms->toBe(30)
        ->response_time_histogram->toBe([10 => 1, 30 => 1]);
});

it('gives the week and month summaries the raw requests give, with the requests since the last run', function (string $label) {
    foreach ([[200, 12], [200, 30], [404, 7], [500, 45], [null, 3], [200, null]] as $i => [$statusCode, $durationMs]) {
        ($this->trace)(($i * 29 + 1).' hours', $statusCode, $durationMs);
        ($this->trace)(($i * 29 + 1).' hours', $statusCode, $durationMs, $this->staging);
    }
    ($this->trace)('3 days', 200, 41);

    $this->artisan('watch:rollup')->assertSuccessful();
    $this->travel(3)->minutes();
    ($this->trace)('1 minute', 500, 25);

    $range = TimeRange::fromLabel($label);

    foreach ([new EnvironmentFilter, new EnvironmentFilter([$this->staging->id], ['staging'])] as $environments) {
        expect(RequestRollups::summary($this->project, $range, $environments))->not->toBeNull()
            ->and(($this->rounded)((new RequestStats)->summary($this->project, $range, $environments)))
            ->toEqual(($this->rounded)(($this->rawSummary)($range, $environments)));
    }

    $dashboard = (new DashboardStats)->forProject($this->project, $range, new EnvironmentFilter)['activity'];
    expect($dashboard['requests']['total'])->toBe(14)
        ->and($dashboard['duration']['p99_ms'])->toBe(45.0);
})->with(['7d', '14d', '30d']);

it('reads percentiles from the histogram to within 1%', function () {
    foreach ([120, 980, 15_250, 61_000] as $durationMs) {
        ($this->trace)('5 hours', 200, $durationMs);
    }

    $this->artisan('watch:rollup')->assertSuccessful();

    $range = TimeRange::fromLabel('7d');
    $rolledUp = (new RequestStats)->summary($this->project, $range, new EnvironmentFilter);
    $raw = ($this->rawSummary)($range, new EnvironmentFilter);

    $bucket = TimeSeries::bucketIndex($range, now()->subHours(5));
    $withoutPercentiles = fn (array $summary): array => [
        ...Arr::except($summary, ['duration', 'buckets']),
        'buckets' => array_map(fn (array $bucket): array => Arr::except($bucket, 'p95_duration'), $summary['buckets']),
    ];

    expect(($this->rounded)($withoutPercentiles($rolledUp)))->toEqual(($this->rounded)($withoutPercentiles($raw)))
        ->and($rolledUp['duration']['p95_ms'])->toEqualWithDelta($raw['duration']['p95_ms'], $raw['duration']['p95_ms'] * 0.01)
        ->and($rolledUp['buckets'][$bucket]['p95_duration'])->toEqualWithDelta($raw['buckets'][$bucket]['p95_duration'], $raw['buckets'][$bucket]['p95_duration'] * 0.01)
        ->and($raw['buckets'][$bucket]['p95_duration'])->toBe(15_250.0);
});

it('picks up requests that arrive late in the hour before the last run', function () {
    ($this->trace)('10 minutes', 200, 10);
    $this->artisan('watch:rollup')->assertSuccessful();

    $this->travel(30)->minutes();
    ($this->trace)('70 minutes', 200, 10);
    $this->artisan('watch:rollup')->assertSuccessful();

    expect(Metric::query()->sum('requests_count'))->toEqual(2)
        ->and(RequestRollups::summary($this->project, TimeRange::fromLabel('7d'), new EnvironmentFilter)['totals']['total'])->toBe(2);
});

it('leaves the summary to the raw requests until the rollups have run, and for short ranges', function () {
    ($this->trace)('2 hours', 200, 10);

    expect(RequestRollups::summary($this->project, TimeRange::fromLabel('7d'), new EnvironmentFilter))->toBeNull();

    $this->artisan('watch:rollup')->assertSuccessful();

    expect(RequestRollups::summary($this->project, TimeRange::fromLabel('24h'), new EnvironmentFilter))->toBeNull()
        ->and(RequestRollups::summary($this->project, TimeRange::fromLabel('7d'), new EnvironmentFilter))->not->toBeNull();
});

it('keeps short durations exact in the histogram and long ones within 1%', function () {
    foreach (range(0, 50) as $milliseconds) {
        expect(RequestRollups::bin($milliseconds))->toBe($milliseconds);
    }

    foreach ([59, 999, 12_345, 3_600_000] as $milliseconds) {
        expect(RequestRollups::bin($milliseconds))->toEqualWithDelta($milliseconds, $milliseconds * 0.01);
    }
});
