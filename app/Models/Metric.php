<?php

namespace App\Models;

use App\Watch\Databases;
use Database\Factories\MetricFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rollup of a project environment's requests over a period, written by `php artisan watch:rollup`.
 *
 * `success_count` counts the responses under 400, `errors_count` every 4xx and 5xx response and `server_errors_count`
 * the 5xx ones; a request without a status code is in none of them. The histogram maps a duration in milliseconds,
 * accurate to about 1%, to the number of requests that took it.
 */
#[Fillable([
    'project_id',
    'environment_id',
    'period_start',
    'period_end',
    'aggregation_level',
    'environment',
    'requests_count',
    'errors_count',
    'slow_requests_count',
    'avg_response_time_ms',
    'p50_response_time_ms',
    'p95_response_time_ms',
    'p99_response_time_ms',
    'total_queries',
    'avg_query_time_ms',
    'success_count',
    'server_errors_count',
    'duration_count',
    'duration_sum_ms',
    'min_response_time_ms',
    'max_response_time_ms',
    'response_time_histogram',
])]
class Metric extends Model
{
    protected $connection = Databases::TELEMETRY;

    /** @use HasFactory<MetricFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'requests_count' => 'integer',
            'errors_count' => 'integer',
            'slow_requests_count' => 'integer',
            'avg_response_time_ms' => 'decimal:2',
            'p50_response_time_ms' => 'integer',
            'p95_response_time_ms' => 'integer',
            'p99_response_time_ms' => 'integer',
            'total_queries' => 'integer',
            'avg_query_time_ms' => 'decimal:3',
            'success_count' => 'integer',
            'server_errors_count' => 'integer',
            'duration_count' => 'integer',
            'duration_sum_ms' => 'integer',
            'min_response_time_ms' => 'integer',
            'max_response_time_ms' => 'integer',
            'response_time_histogram' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
