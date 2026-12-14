<?php

namespace App\Http\Controllers\Project;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Watch\Stats\EnvironmentFilter;
use App\Watch\Stats\JobStats;
use App\Watch\Stats\StatsCache;
use App\Watch\Stats\TimeRange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class JobsController extends Controller
{
    public function index(Project $project, Request $request, JobStats $stats): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '24h')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);
        $search = trim($request->string('search')->toString()) ?: null;
        $sort = $request->string('sort')->toString() ?: null;
        $dir = $request->string('dir')->toString() ?: null;
        $page = max(1, (int) $request->integer('page', 1));

        return Inertia::render('projects/jobs/index', [
            'summary' => StatsCache::remember('jobs.summary', $project, $range, $environments, [], fn () => $stats->summary($project, $range, $environments)),
            'jobs' => StatsCache::remember('jobs.list', $project, $range, $environments, [$search, $sort, $dir, $page], fn () => $stats->paginatedJobs($project, $range, $environments, $search, $sort, $dir, $page, 25)),
            'selectedRange' => $range->label,
            'filters' => [
                'search' => $search,
                'sort' => $sort ?? 'job_class',
                'dir' => $dir ?? 'asc',
            ],
        ]);
    }

    public function show(Project $project, Request $request, JobStats $stats, string $job): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '30d')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);

        $jobClass = $this->decodeJobClass($job);
        $detail = $stats->jobDetail($project, $range, $environments, $jobClass);

        abort_if($detail === null, 404);

        return Inertia::render('projects/jobs/show', [
            'detail' => $detail,
            'selectedRange' => $range->label,
        ]);
    }

    private function decodeJobClass(string $segment): string
    {
        return str_replace('--', '\\', $segment);
    }

    public static function encodeJobClass(string $jobClass): string
    {
        return str_replace('\\', '--', $jobClass);
    }
}
