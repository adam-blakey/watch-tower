<?php

namespace App\Http\Controllers\Project;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Watch\Stats\EnvironmentFilter;
use App\Watch\Stats\RequestStats;
use App\Watch\Stats\TimeRange;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class RequestsController extends Controller
{
    private const STATUSES = ['success', 'client_error', 'server_error'];

    private const CACHE_SECONDS = 30;

    public function index(Project $project, Request $request, RequestStats $stats): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '24h')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);
        $userId = $request->string('user_id')->toString() ?: null;
        $search = trim($request->string('search')->toString()) ?: null;
        $routeMethod = $request->string('route_method')->toString() ?: null;
        $routeUri = $request->string('route_uri')->toString() ?: null;
        $excludeHealthChecks = $request->boolean('exclude_health_checks');
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : null;

        $filters = [$range->label, $environments->ids, $userId, $search, $routeMethod, $routeUri, $status, $excludeHealthChecks];
        $cacheKey = "requests:{$project->id}:".md5(serialize($filters));

        // Every stat scans the whole window, so cache briefly in the configured store (Redis when CACHE_STORE=redis).
        $data = Cache::remember($cacheKey, self::CACHE_SECONDS, fn (): array => [
            'summary' => $stats->summary($project, $range, $environments, $userId, $status, $excludeHealthChecks),
            'routes' => $stats->routes($project, $range, $environments, $userId, $search, $status, $excludeHealthChecks),
            'users' => $stats->topUsers($project, $range, $environments),
            'routeDetail' => $routeMethod !== null && $routeUri !== null
                ? $stats->routeDetail($project, $range, $environments, $routeMethod, $routeUri, $userId, $status, $excludeHealthChecks)
                : null,
        ]);

        return Inertia::render('projects/requests/index', [
            ...$data,
            'selectedRange' => $range->label,
            'filters' => [
                'user_id' => $userId,
                'search' => $search,
                'route_method' => $routeMethod,
                'route_uri' => $routeUri,
                'status' => $status,
                'exclude_health_checks' => $excludeHealthChecks,
            ],
        ]);
    }
}
