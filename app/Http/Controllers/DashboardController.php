<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Watch\Stats\DashboardStats;
use App\Watch\Stats\EnvironmentFilter;
use App\Watch\Stats\TimeRange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const CACHE_SECONDS = 30;

    /**
     * Opens the user's first project, or explains why there is none to open.
     */
    public function home(Request $request): RedirectResponse|Response
    {
        $user = $request->user();

        $project = $user->isSuperAdmin()
            ? Project::query()->orderBy('created_at')->first()
            : $user->projects()->orderBy('created_at')->first();

        if (! $project) {
            return Inertia::render('home', [
                'reason' => Project::query()->exists() ? 'not_assigned' : 'no_projects',
            ]);
        }

        return redirect()->route('projects.dashboard', $project);
    }

    public function show(Project $project, Request $request, DashboardStats $stats): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '24h')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);
        $excludeHealthChecks = $request->boolean('exclude_health_checks');

        // Keyed on the health check flag too, so the with and without variants are cached side by side.
        $cacheKey = "dashboard:{$project->id}:".md5(serialize([$range->label, $environments->ids, $excludeHealthChecks]));

        return Inertia::render('projects/dashboard', [
            'stats' => Cache::remember($cacheKey, self::CACHE_SECONDS, fn (): array => $stats->forProject($project, $range, $environments, $excludeHealthChecks)),
            'selectedRange' => $range->label,
        ]);
    }
}
