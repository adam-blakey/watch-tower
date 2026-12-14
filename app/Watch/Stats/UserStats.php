<?php

namespace App\Watch\Stats;

use App\Models\Environment;
use App\Models\ErrorOccurrence;
use App\Models\Project;
use App\Models\QueueJobRun;
use App\Models\Trace;
use Carbon\CarbonImmutable;

/**
 * Users are told apart by environment as well as id: ids come from each environment's own database, so user `1` in
 * staging and user `1` in production are different people.
 */
class UserStats
{
    /**
     * @return array{
     *   authenticated_users:int,
     *   total_requests:int,
     *   authenticated_requests:int,
     *   guest_requests:int,
     *   user_buckets: list<array{bucket:string,count:int}>,
     *   request_buckets: list<array{bucket:string,authenticated:int,guest:int}>
     * }
     */
    public function summary(Project $project, TimeRange $range, EnvironmentFilter $environments): array
    {
        $base = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to]);

        $totals = (clone $base)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN user_identifier IS NOT NULL THEN 1 ELSE 0 END) AS authenticated')
            ->selectRaw('SUM(CASE WHEN user_identifier IS NULL THEN 1 ELSE 0 END) AS guest')
            ->first();

        $users = $base->toBase()->newQuery()
            ->fromSub((clone $base)->whereNotNull('user_identifier')->select('environment_id', 'user_identifier')->distinct(), 'users')
            ->count();

        $requestBuckets = TimeSeries::buckets($base, $range, [
            'authenticated' => 'SUM(CASE WHEN user_identifier IS NOT NULL THEN 1 ELSE 0 END)',
            'guest' => 'SUM(CASE WHEN user_identifier IS NULL THEN 1 ELSE 0 END)',
        ]);

        $usersPerBucket = $base->toBase()->newQuery()
            ->fromSub(TimeSeries::bucketed((clone $base)->whereNotNull('user_identifier'), $range, ['environment_id', 'user_identifier'])->distinct(), 'bucket_users')
            ->selectRaw('bucket, COUNT(*) AS count')
            ->groupBy('bucket')
            ->pluck('count', 'bucket');

        return [
            'authenticated_users' => $users,
            'total_requests' => (int) ($totals?->total ?? 0),
            'authenticated_requests' => (int) ($totals?->authenticated ?? 0),
            'guest_requests' => (int) ($totals?->guest ?? 0),
            'user_buckets' => array_map(
                fn (array $bucket, int $index): array => ['bucket' => $bucket['bucket'], 'count' => (int) ($usersPerBucket[$index] ?? 0)],
                $requestBuckets,
                array_keys($requestBuckets),
            ),
            'request_buckets' => $requestBuckets,
        ];
    }

    /**
     * @return list<array{
     *   id:string, environment: array{slug:string, name:string}, email:string|null, name:string|null,
     *   requests_total:int, requests_2xx:int, requests_4xx:int, requests_5xx:int,
     *   queued_jobs:int, exceptions:int, last_seen:string|null
     * }>
     */
    public function list(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $search = null): array
    {
        $trace = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereNotNull('user_identifier')
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->selectRaw('environment_id, user_identifier AS id, MAX(user_email) AS email, MAX(user_name) AS name')
            ->selectRaw('COUNT(*) AS requests_total')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS requests_2xx')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS requests_4xx')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS requests_5xx')
            ->selectRaw('MAX(occurred_at) AS last_seen')
            ->groupBy('environment_id', 'user_identifier')
            ->get();

        $jobs = QueueJobRun::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereNotNull('user_identifier')
            ->whereBetween('dispatched_at', [$range->from, $range->to])
            ->selectRaw('environment_id, user_identifier AS id, COUNT(*) AS queued_jobs')
            ->groupBy('environment_id', 'user_identifier')
            ->get()
            ->mapWithKeys(fn ($row): array => [$row->environment_id.'|'.$row->id => (int) $row->queued_jobs]);

        $errors = ErrorOccurrence::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereNotNull('user_identifier')
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->selectRaw('environment_id, user_identifier AS id, COUNT(*) AS exceptions')
            ->groupBy('environment_id', 'user_identifier')
            ->get()
            ->mapWithKeys(fn ($row): array => [$row->environment_id.'|'.$row->id => (int) $row->exceptions]);

        $projectEnvironments = $project->environments->keyBy('id');

        $rows = [];
        foreach ($trace as $row) {
            $environment = $projectEnvironments->get($row->environment_id);

            // An environment that is being deleted has no page to link the user to.
            if ($environment === null) {
                continue;
            }

            $key = $row->environment_id.'|'.$row->id;
            $name = $row->name !== null ? (string) $row->name : null;
            $email = $row->email !== null ? (string) $row->email : null;

            if ($search !== null && $search !== '') {
                $needle = strtolower($search);
                $haystack = strtolower(($name ?? '').' '.($email ?? ''));
                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $rows[] = [
                'id' => (string) $row->id,
                'environment' => ['slug' => $environment->slug, 'name' => $environment->name],
                'email' => $email,
                'name' => $name,
                'requests_total' => (int) $row->requests_total,
                'requests_2xx' => (int) $row->requests_2xx,
                'requests_4xx' => (int) $row->requests_4xx,
                'requests_5xx' => (int) $row->requests_5xx,
                'queued_jobs' => $jobs[$key] ?? 0,
                'exceptions' => $errors[$key] ?? 0,
                'last_seen' => $row->last_seen !== null ? CarbonImmutable::parse($row->last_seen)->toIso8601String() : null,
            ];
        }

        usort($rows, fn (array $a, array $b): int => $b['requests_total'] <=> $a['requests_total']);

        return $rows;
    }

    /**
     * @return array{
     *   id:string, environment: array{slug:string, name:string}, email:string|null, name:string|null, last_seen:string|null,
     *   summary: array{total:int, success:int, client_error:int, server_error:int},
     *   request_buckets: list<array{bucket:string,success:int,client_error:int,server_error:int}>,
     *   top_routes: list<array{method:string,uri:string,count:int}>,
     *   slowest_routes: list<array{method:string,uri:string,p95_ms:float|null,count:int}>,
     *   top_jobs: list<array{job_class:string,count:int}>,
     *   recent_requests: list<array{id:string,method:string,uri:string,status_code:int|null,duration_ms:int|null,occurred_at:string|null}>
     * }|null
     */
    public function detail(Project $project, Environment $environment, string $userIdentifier, TimeRange $range): ?array
    {
        $base = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->where('environment_id', $environment->id)
            ->where('user_identifier', $userIdentifier)
            ->whereBetween('occurred_at', [$range->from, $range->to]);

        $profile = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->where('environment_id', $environment->id)
            ->where('user_identifier', $userIdentifier)
            ->orderByDesc('occurred_at')
            ->first(['user_identifier', 'user_email', 'user_name', 'occurred_at']);

        if ($profile === null) {
            return null;
        }

        $totals = (clone $base)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS success')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS client_error')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_error')
            ->first();

        // A missing status code charts as a success, as it always has.
        $buckets = TimeSeries::buckets($base, $range, [
            'success' => 'SUM(CASE WHEN COALESCE(status_code, 0) < 400 THEN 1 ELSE 0 END)',
            'client_error' => 'SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END)',
            'server_error' => 'SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END)',
        ]);

        $topRoutes = (clone $base)
            ->selectRaw('method, uri, COUNT(*) AS count')
            ->groupBy('method', 'uri')
            ->orderByDesc('count')
            ->limit(5)
            ->get()
            ->map(fn ($row): array => [
                'method' => (string) $row->method,
                'uri' => (string) $row->uri,
                'count' => (int) $row->count,
            ])
            ->all();

        $routeCounts = (clone $base)
            ->whereNotNull('duration_ms')
            ->selectRaw('method, uri, COUNT(*) AS count')
            ->groupBy('method', 'uri')
            ->get();
        $p95ByRoute = Percentile::byGroup($base, 'duration_ms', ['method', 'uri']);

        $slowestRoutes = $routeCounts
            ->map(fn ($row): array => [
                'method' => (string) $row->method,
                'uri' => (string) $row->uri,
                'p95_ms' => $p95ByRoute[$row->method.'|'.$row->uri] ?? null,
                'count' => (int) $row->count,
            ])
            ->sortByDesc('p95_ms')
            ->values()
            ->take(5)
            ->all();

        $topJobs = QueueJobRun::query()
            ->where('project_id', $project->id)
            ->where('environment_id', $environment->id)
            ->where('user_identifier', $userIdentifier)
            ->whereBetween('dispatched_at', [$range->from, $range->to])
            ->selectRaw('job_class, COUNT(*) AS count')
            ->groupBy('job_class')
            ->orderByDesc('count')
            ->limit(5)
            ->get()
            ->map(fn ($row): array => [
                'job_class' => (string) $row->job_class,
                'count' => (int) $row->count,
            ])
            ->all();

        $recent = (clone $base)
            ->orderByDesc('occurred_at')
            ->limit(50)
            ->get(['id', 'method', 'uri', 'status_code', 'duration_ms', 'occurred_at'])
            ->map(fn (Trace $t): array => [
                'id' => (string) $t->id,
                'method' => (string) $t->method,
                'uri' => (string) $t->uri,
                'status_code' => $t->status_code,
                'duration_ms' => $t->duration_ms,
                'occurred_at' => $t->occurred_at?->toIso8601String(),
            ])
            ->all();

        return [
            'id' => (string) $profile->user_identifier,
            'environment' => ['slug' => $environment->slug, 'name' => $environment->name],
            'email' => $profile->user_email !== null ? (string) $profile->user_email : null,
            'name' => $profile->user_name !== null ? (string) $profile->user_name : null,
            'last_seen' => $profile->occurred_at?->toIso8601String(),
            'summary' => [
                'total' => (int) ($totals?->total ?? 0),
                'success' => (int) ($totals?->success ?? 0),
                'client_error' => (int) ($totals?->client_error ?? 0),
                'server_error' => (int) ($totals?->server_error ?? 0),
            ],
            'request_buckets' => $buckets,
            'top_routes' => $topRoutes,
            'slowest_routes' => $slowestRoutes,
            'top_jobs' => $topJobs,
            'recent_requests' => $recent,
        ];
    }
}
