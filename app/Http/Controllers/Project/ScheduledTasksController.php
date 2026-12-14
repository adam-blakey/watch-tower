<?php

namespace App\Http\Controllers\Project;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Watch\Stats\EnvironmentFilter;
use App\Watch\Stats\ScheduledTaskStats;
use App\Watch\Stats\StatsCache;
use App\Watch\Stats\TimeRange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ScheduledTasksController extends Controller
{
    public function index(Project $project, Request $request, ScheduledTaskStats $stats): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '24h')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);
        $search = trim($request->string('search')->toString()) ?: null;
        $sort = $request->string('sort')->toString() ?: null;
        $dir = $request->string('dir')->toString() ?: null;
        $page = max(1, (int) $request->integer('page', 1));

        return Inertia::render('projects/scheduled-tasks/index', [
            'summary' => StatsCache::remember('scheduled-tasks.summary', $project, $range, $environments, [], fn () => $stats->summary($project, $range, $environments)),
            'tasks' => StatsCache::remember('scheduled-tasks.list', $project, $range, $environments, [$search, $sort, $dir, $page], fn () => $stats->paginatedTasks($project, $range, $environments, $search, $sort, $dir, $page, 25)),
            'selectedRange' => $range->label,
            'filters' => [
                'search' => $search,
                'sort' => $sort ?? 'task',
                'dir' => $dir ?? 'asc',
            ],
        ]);
    }

    public function show(Project $project, Request $request, ScheduledTaskStats $stats, string $task): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '30d')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);

        $detail = $stats->taskDetail($project, $range, $environments, $task);

        abort_if($detail === null, 404);

        return Inertia::render('projects/scheduled-tasks/show', [
            'detail' => $detail,
            'selectedRange' => $range->label,
        ]);
    }
}
