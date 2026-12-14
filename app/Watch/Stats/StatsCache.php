<?php

namespace App\Watch\Stats;

use App\Models\Project;
use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps each stat of a page for 30 seconds in the configured cache store, keyed by the page's filters. Every stat
 * scans the whole range, so this spares the database when people reload, page through a list or switch between
 * filters, and a filter that only one stat uses leaves the others cached.
 */
final class StatsCache
{
    private const SECONDS = 30;

    /**
     * @param  array<int, mixed>  $filters  the filters besides the range and environments that the stat depends on
     */
    public static function remember(string $stat, Project $project, TimeRange $range, EnvironmentFilter $environments, array $filters, Closure $compute): mixed
    {
        $key = "stats:{$stat}:{$project->id}:".md5(serialize([$range->label, $environments->ids, $filters]));

        // A paginator is kept as the array it is sent as, so every cache store can serialize it.
        return Cache::remember($key, self::SECONDS, function () use ($compute): mixed {
            $value = $compute();

            return $value instanceof Arrayable ? $value->toArray() : $value;
        });
    }
}
