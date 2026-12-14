<?php

namespace App\Watch\Stats;

use App\Models\ErrorOccurrence;
use App\Models\Project;
use App\Models\QueueJobRun;
use App\Models\Trace;

class DashboardStats
{
    /**
     * @return array{
     *   range: array{from: string, to: string, label: string},
     *   activity: array<string, mixed>,
     *   exceptions: array<string, mixed>,
     *   jobs: array<string, mixed>
     * }
     */
    public function forProject(Project $project, TimeRange $range, EnvironmentFilter $environments, bool $excludeHealthChecks = false): array
    {
        return [
            'range' => [
                'from' => $range->from->toIso8601String(),
                'to' => $range->to->toIso8601String(),
                'label' => $range->label,
            ],
            'activity' => $this->activity($project, $range, $environments, $excludeHealthChecks),
            'exceptions' => $this->exceptions($project, $range, $environments),
            'jobs' => $this->jobs($project, $range, $environments),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function activity(Project $project, TimeRange $range, EnvironmentFilter $environments, bool $excludeHealthChecks): array
    {
        // Rollups count every request, so they can't leave health checks out.
        $rolledUp = $excludeHealthChecks ? null : RequestRollups::summary($project, $range, $environments);

        if ($rolledUp !== null) {
            return ['requests' => $rolledUp['totals'], 'duration' => $rolledUp['duration'], 'buckets' => $rolledUp['buckets']];
        }

        $traces = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->when($excludeHealthChecks, fn ($query) => $query->whereNotIn('uri', RequestStats::HEALTH_CHECK_URIS));

        $stats = (clone $traces)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS success')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS client_error')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_error')
            ->selectRaw('MIN(duration_ms) AS min_duration')
            ->selectRaw('MAX(duration_ms) AS max_duration')
            ->selectRaw('AVG(duration_ms) AS avg_duration')
            ->first();

        // A missing status code charts as a success, as it always has.
        $buckets = TimeSeries::buckets($traces, $range, [
            'success' => 'SUM(CASE WHEN COALESCE(status_code, 0) < 400 THEN 1 ELSE 0 END)',
            'client_error' => 'SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END)',
            'server_error' => 'SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END)',
        ], 'duration_ms');

        return [
            'requests' => [
                'total' => (int) ($stats?->total ?? 0),
                'success' => (int) ($stats?->success ?? 0),
                'client_error' => (int) ($stats?->client_error ?? 0),
                'server_error' => (int) ($stats?->server_error ?? 0),
            ],
            'duration' => [
                'min_ms' => $stats?->min_duration !== null ? (int) $stats->min_duration : null,
                'max_ms' => $stats?->max_duration !== null ? (int) $stats->max_duration : null,
                'avg_ms' => $stats?->avg_duration !== null ? (float) $stats->avg_duration : null,
                'p95_ms' => Percentile::of($traces, 'duration_ms'),
                'p99_ms' => Percentile::of($traces, 'duration_ms', 99),
            ],
            'buckets' => $buckets,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function exceptions(Project $project, TimeRange $range, EnvironmentFilter $environments): array
    {
        $count = ErrorOccurrence::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->count();

        return [
            'total' => $count,
            'window_label' => $range->humanLabel(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jobs(Project $project, TimeRange $range, EnvironmentFilter $environments): array
    {
        $jobs = QueueJobRun::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('created_at', [$range->from, $range->to]);

        $stats = (clone $jobs)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS processed")
            ->selectRaw("SUM(CASE WHEN status = 'released' THEN 1 ELSE 0 END) AS released")
            ->selectRaw('MIN(duration_ms) AS min_duration')
            ->selectRaw('MAX(duration_ms) AS max_duration')
            ->selectRaw('AVG(duration_ms) AS avg_duration')
            ->first();

        return [
            'total' => (int) ($stats?->total ?? 0),
            'failed' => (int) ($stats?->failed ?? 0),
            'processed' => (int) ($stats?->processed ?? 0),
            'released' => (int) ($stats?->released ?? 0),
            'duration' => [
                'min_ms' => $stats?->min_duration !== null ? (int) $stats->min_duration : null,
                'max_ms' => $stats?->max_duration !== null ? (int) $stats->max_duration : null,
                'avg_ms' => $stats?->avg_duration !== null ? (float) $stats->avg_duration : null,
                'p95_ms' => Percentile::of($jobs, 'duration_ms'),
            ],
            'buckets' => TimeSeries::buckets($jobs, $range, [
                'total' => 'COUNT(*)',
                'failed' => "SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END)",
            ], timeColumn: 'created_at'),
        ];
    }
}
