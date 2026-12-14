<?php

namespace App\Console\Commands;

use App\Models\MaintenanceRun;
use App\Models\Project;
use App\Models\Trace;
use App\Watch\Stats\RequestRollups;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Rolls each project's requests up per environment and hour, for the week and month charts.
 *
 * The first run rolls up every request still kept. Later runs redo the hours since the hour before the previous run,
 * which also picks up requests that arrived a little late. A request that arrives more than an hour late is missed by
 * the rollups until its hour is redone.
 */
#[Signature('watch:rollup')]
#[Description('Roll up each project\'s requests per hour for the long-range charts')]
class RollUpRequests extends Command
{
    public function handle(): int
    {
        $startedAt = CarbonImmutable::now();
        $previousRun = MaintenanceRun::query()->find(MaintenanceRun::TASK_ROLLUP)?->started_at;
        $written = 0;

        foreach (Project::query()->with('environments')->get() as $project) {
            $from = $previousRun !== null
                ? $previousRun->toImmutable()->subHour()
                : Trace::query()->excludingStubs()->where('project_id', $project->id)->min('occurred_at');

            if ($from !== null) {
                $written += RequestRollups::rollUp($project, CarbonImmutable::parse($from), $startedAt);
            }
        }

        MaintenanceRun::recordFinished(MaintenanceRun::TASK_ROLLUP, $startedAt, 0);

        $this->components->info("Wrote {$written} hourly request rollups.");

        return self::SUCCESS;
    }
}
