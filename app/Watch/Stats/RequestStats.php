<?php

namespace App\Watch\Stats;

use App\Models\Project;
use App\Models\Trace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class RequestStats
{
    /**
     * The per-stage timing columns of a request, in the order the request runs through them.
     */
    private const STAGE_COLUMNS = [
        'bootstrap_ms',
        'before_middleware_ms',
        'action_ms',
        'render_ms',
        'after_middleware_ms',
        'sending_ms',
        'terminating_ms',
    ];

    /**
     * Route paths of health-check endpoints, hidden when health checks are excluded.
     * shortcut: fixed list of common paths, make it a per-project setting if apps use other paths.
     */
    public const HEALTH_CHECK_URIS = ['/up', '/health', '/healthz'];

    /**
     * @return array{
     *   totals: array{total:int, success:int, client_error:int, server_error:int},
     *   duration: array{min_ms: int|null, max_ms: int|null, avg_ms: float|null, p95_ms: float|null},
     *   buckets: list<array{bucket:string,success:int,client_error:int,server_error:int,avg_duration:float|null,p95_duration:float|null}>
     * }
     */
    public function summary(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $userId = null, ?string $status = null, bool $excludeHealthChecks = false): array
    {
        $unfiltered = ($userId === null || $userId === '') && $status === null && ! $excludeHealthChecks;
        $rolledUp = $unfiltered ? RequestRollups::summary($project, $range, $environments) : null;

        if ($rolledUp !== null) {
            return ['totals' => $rolledUp['totals'], 'duration' => Arr::except($rolledUp['duration'], 'p99_ms'), 'buckets' => $rolledUp['buckets']];
        }

        $base = $this->baseQuery($project, $range, $environments, $userId, $status, $excludeHealthChecks);

        $stats = (clone $base)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS success')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS client_error')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_error')
            ->selectRaw('MIN(duration_ms) AS min_duration')
            ->selectRaw('MAX(duration_ms) AS max_duration')
            ->selectRaw('AVG(duration_ms) AS avg_duration')
            ->first();

        return [
            'totals' => [
                'total' => (int) ($stats?->total ?? 0),
                'success' => (int) ($stats?->success ?? 0),
                'client_error' => (int) ($stats?->client_error ?? 0),
                'server_error' => (int) ($stats?->server_error ?? 0),
            ],
            'duration' => [
                'min_ms' => $stats?->min_duration !== null ? (int) $stats->min_duration : null,
                'max_ms' => $stats?->max_duration !== null ? (int) $stats->max_duration : null,
                'avg_ms' => $stats?->avg_duration !== null ? (float) $stats->avg_duration : null,
                'p95_ms' => Percentile::of($base, 'duration_ms'),
            ],
            'buckets' => $this->buckets($base, $range),
        ];
    }

    /**
     * @return list<array{method:string,uri:string,route_name:string|null,route_action:string|null,success:int,client_error:int,server_error:int,total:int,avg_ms:float|null,p95_ms:float|null}>
     */
    public function routes(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $userId = null, ?string $search = null, ?string $status = null, bool $excludeHealthChecks = false): array
    {
        $base = $this->baseQuery($project, $range, $environments, $userId, $status, $excludeHealthChecks);

        if ($search !== null && $search !== '') {
            $like = '%'.$search.'%';
            $base->where(function (Builder $query) use ($like) {
                $query->where('uri', 'like', $like)->orWhere('method', 'like', $like)->orWhere('route_name', 'like', $like);
            });
        }

        $rows = (clone $base)
            ->selectRaw('method, uri')
            ->selectRaw('MAX(route_name) AS route_name')
            ->selectRaw('MAX(route_action) AS route_action')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS success')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS client_error')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_error')
            ->selectRaw('AVG(duration_ms) AS avg_ms')
            ->groupBy('method', 'uri')
            ->get();

        $p95ByRoute = Percentile::byGroup($base, 'duration_ms', ['method', 'uri']);

        return $rows
            ->map(function ($row) use ($p95ByRoute) {
                return [
                    'method' => (string) $row->method,
                    'uri' => (string) $row->uri,
                    'route_name' => $row->route_name !== null ? (string) $row->route_name : null,
                    'route_action' => $row->route_action !== null ? (string) $row->route_action : null,
                    'success' => (int) $row->success,
                    'client_error' => (int) $row->client_error,
                    'server_error' => (int) $row->server_error,
                    'total' => (int) $row->total,
                    'avg_ms' => $row->avg_ms !== null ? (float) $row->avg_ms : null,
                    'p95_ms' => $p95ByRoute[$row->method.'|'.$row->uri] ?? null,
                ];
            })
            ->sortBy('uri')
            ->values()
            ->all();
    }

    /**
     * @return array{
     *   method:string, uri:string,
     *   route: array{name: string|null, action: string|null, domain: string|null},
     *   stages: array{bootstrap: float|null, before_middleware: float|null, action: float|null, render: float|null, after_middleware: float|null, sending: float|null, terminating: float|null},
     *   sizes: array{avg_request_bytes: float|null, avg_response_bytes: float|null},
     *   totals: array{total:int, success:int, client_error:int, server_error:int},
     *   duration: array{avg_ms: float|null, p95_ms: float|null},
     *   buckets: list<array{bucket:string,success:int,client_error:int,server_error:int,avg_duration:float|null,p95_duration:float|null}>,
     *   recent: list<array{id:string,lazy_loads:int|null,hydrated_models:int|null,status_code:int|null,duration_ms:int|null,stages: array{bootstrap: float|null, before_middleware: float|null, action: float|null, render: float|null, after_middleware: float|null, sending: float|null, terminating: float|null},occurred_at:string|null,user_identifier:string|null}>
     * }|null
     */
    public function routeDetail(Project $project, TimeRange $range, EnvironmentFilter $environments, string $method, string $uri, ?string $userId = null, ?string $status = null, bool $excludeHealthChecks = false): ?array
    {
        $base = $this->baseQuery($project, $range, $environments, $userId, $status, $excludeHealthChecks)
            ->where('method', $method)
            ->where('uri', $uri);

        if ((clone $base)->doesntExist()) {
            return null;
        }

        $stats = (clone $base)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status_code < 400 THEN 1 ELSE 0 END) AS success')
            ->selectRaw('SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END) AS client_error')
            ->selectRaw('SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_error')
            ->selectRaw('AVG(duration_ms) AS avg_ms')
            ->first();

        $details = (clone $base)
            ->selectRaw('MAX(route_name) AS route_name')
            ->selectRaw('MAX(route_action) AS route_action')
            ->selectRaw('MAX(route_domain) AS route_domain')
            ->selectRaw('AVG(request_size_bytes) AS avg_request_bytes')
            ->selectRaw('AVG(response_size_bytes) AS avg_response_bytes')
            ->first();

        $stageQuery = clone $base;
        foreach (self::STAGE_COLUMNS as $column) {
            $stageQuery->whereNotNull($column)->selectRaw("AVG({$column}) AS {$column}");
        }
        $stageAverages = $stageQuery->first();

        $recent = (clone $base)
            ->orderByDesc('occurred_at')
            ->limit(20)
            ->get(['id', 'lazy_loads', 'hydrated_models', 'method', 'uri', 'status_code', 'duration_ms', ...self::STAGE_COLUMNS, 'occurred_at', 'user_identifier'])
            ->map(fn (Trace $trace) => [
                'id' => $trace->id,
                'lazy_loads' => $trace->lazy_loads,
                'hydrated_models' => $trace->hydrated_models,
                'method' => $trace->method,
                'uri' => $trace->uri,
                'status_code' => $trace->status_code,
                'duration_ms' => $trace->duration_ms,
                'stages' => $this->stages($trace),
                'occurred_at' => $trace->occurred_at?->toIso8601String(),
                'user_identifier' => $trace->user_identifier,
            ])
            ->all();

        return [
            'method' => $method,
            'uri' => $uri,
            'route' => [
                'name' => $details?->route_name !== null ? (string) $details->route_name : null,
                'action' => $details?->route_action !== null ? (string) $details->route_action : null,
                'domain' => $details?->route_domain !== null ? (string) $details->route_domain : null,
            ],
            'stages' => $this->stages($stageAverages),
            'sizes' => [
                'avg_request_bytes' => $details?->avg_request_bytes !== null ? (float) $details->avg_request_bytes : null,
                'avg_response_bytes' => $details?->avg_response_bytes !== null ? (float) $details->avg_response_bytes : null,
            ],
            'totals' => [
                'total' => (int) ($stats?->total ?? 0),
                'success' => (int) ($stats?->success ?? 0),
                'client_error' => (int) ($stats?->client_error ?? 0),
                'server_error' => (int) ($stats?->server_error ?? 0),
            ],
            'duration' => [
                'avg_ms' => $stats?->avg_ms !== null ? (float) $stats->avg_ms : null,
                'p95_ms' => Percentile::of($base, 'duration_ms'),
            ],
            'buckets' => $this->buckets($base, $range),
            'recent' => $recent,
        ];
    }

    /**
     * @return list<array{id:string,email:string|null,count:int}>
     */
    public function topUsers(Project $project, TimeRange $range, EnvironmentFilter $environments, int $limit = 30): array
    {
        return Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->whereNotNull('user_identifier')
            ->selectRaw('user_identifier AS id, MAX(user_email) AS email, COUNT(*) AS count')
            ->groupBy('user_identifier')
            ->orderByDesc('count')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'email' => $row->email !== null ? (string) $row->email : null,
                'count' => (int) $row->count,
            ])
            ->all();
    }

    /**
     * @param  'success'|'client_error'|'server_error'|null  $status  Limit to one status class, matching the totals' CASE buckets.
     * @return Builder<Trace>
     */
    private function baseQuery(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $userId, ?string $status = null, bool $excludeHealthChecks = false): Builder
    {
        $query = Trace::query()
            ->excludingStubs()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to]);

        if ($userId !== null && $userId !== '') {
            $query->where('user_identifier', $userId);
        }

        match ($status) {
            'success' => $query->where('status_code', '<', 400),
            'client_error' => $query->where('status_code', '>=', 400)->where('status_code', '<', 500),
            'server_error' => $query->where('status_code', '>=', 500),
            default => null,
        };

        if ($excludeHealthChecks) {
            $query->whereNotIn('uri', self::HEALTH_CHECK_URIS);
        }

        return $query;
    }

    /**
     * @param  Builder<Trace>  $query
     * @return list<array{bucket:string,success:int,client_error:int,server_error:int,avg_duration:float|null,p95_duration:float|null}>
     */
    private function buckets(Builder $query, TimeRange $range): array
    {
        // A missing status code charts as a success, as it always has.
        return TimeSeries::buckets($query, $range, [
            'success' => 'SUM(CASE WHEN COALESCE(status_code, 0) < 400 THEN 1 ELSE 0 END)',
            'client_error' => 'SUM(CASE WHEN status_code >= 400 AND status_code < 500 THEN 1 ELSE 0 END)',
            'server_error' => 'SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END)',
        ], 'duration_ms');
    }

    /**
     * The stage timings of one trace, or of a row of per-stage averages. MySQL returns an AVG over a DECIMAL column
     * as a string, hence the explicit cast.
     *
     * @return array{bootstrap: float|null, before_middleware: float|null, action: float|null, render: float|null, after_middleware: float|null, sending: float|null, terminating: float|null}
     */
    private function stages(?Trace $row): array
    {
        $stage = fn (string $column): ?float => $row?->{$column} !== null ? (float) $row->{$column} : null;

        return [
            'bootstrap' => $stage('bootstrap_ms'),
            'before_middleware' => $stage('before_middleware_ms'),
            'action' => $stage('action_ms'),
            'render' => $stage('render_ms'),
            'after_middleware' => $stage('after_middleware_ms'),
            'sending' => $stage('sending_ms'),
            'terminating' => $stage('terminating_ms'),
        ];
    }
}
