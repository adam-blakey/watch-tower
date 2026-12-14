<?php

namespace App\Watch\Stats;

use App\Models\NotificationSend;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class NotificationStats
{
    /**
     * @return array{
     *   totals: array{total:int,total_ms:float,min_ms:float|null,max_ms:float|null,avg_ms:float|null,p95_ms:float|null},
     *   buckets: list<array{bucket:string,count:int,avg_duration:float|null,p95_duration:float|null}>
     * }
     */
    public function summary(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $notificationClass = null): array
    {
        $base = $this->baseQuery($project, $range, $environments, $notificationClass);

        $stats = (clone $base)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(duration_ms) AS total_ms')
            ->selectRaw('MIN(duration_ms) AS min_duration')
            ->selectRaw('MAX(duration_ms) AS max_duration')
            ->selectRaw('AVG(duration_ms) AS avg_duration')
            ->first();

        return [
            'totals' => [
                'total' => (int) ($stats?->total ?? 0),
                'total_ms' => (float) ($stats?->total_ms ?? 0),
                'min_ms' => $stats?->min_duration !== null ? (float) $stats->min_duration : null,
                'max_ms' => $stats?->max_duration !== null ? (float) $stats->max_duration : null,
                'avg_ms' => $stats?->avg_duration !== null ? (float) $stats->avg_duration : null,
                'p95_ms' => Percentile::of($base, 'duration_ms'),
            ],
            'buckets' => $this->buckets($project, $range, $environments, $notificationClass),
        ];
    }

    /**
     * @return LengthAwarePaginator<array-key, array{notification_class:string,hash:string,count:int,avg_ms:float|null,p95_ms:float|null}>
     */
    public function paginatedNotifications(
        Project $project,
        TimeRange $range,
        EnvironmentFilter $environments,
        ?string $search,
        ?string $sort,
        ?string $dir,
        int $page,
        int $perPage,
    ): LengthAwarePaginator {
        return StatsPaginator::paginate(
            items: $this->notifications($project, $range, $environments, $search),
            sortable: [
                'notification_class' => 'string',
                'count' => 'numeric',
                'avg_ms' => 'numeric',
                'p95_ms' => 'numeric',
            ],
            sort: $sort ?? 'notification_class',
            dir: $dir ?? 'asc',
            page: $page,
            perPage: $perPage,
        );
    }

    /**
     * @return list<array{notification_class:string,hash:string,count:int,avg_ms:float|null,p95_ms:float|null}>
     */
    public function notifications(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $search = null): array
    {
        $base = $this->baseQuery($project, $range, $environments);

        if ($search !== null && $search !== '') {
            $base->where('notification_class', 'like', '%'.$search.'%');
        }

        $rows = (clone $base)
            ->selectRaw('notification_class')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('AVG(duration_ms) AS avg_ms')
            ->groupBy('notification_class')
            ->get();

        $p95ByNotificationClass = Percentile::byGroup($base, 'duration_ms', ['notification_class']);

        return $rows
            ->map(function ($row) use ($p95ByNotificationClass) {
                $class = (string) $row->notification_class;

                return [
                    'notification_class' => $class,
                    'hash' => sha1($class),
                    'count' => (int) $row->total,
                    'avg_ms' => $row->avg_ms !== null ? (float) $row->avg_ms : null,
                    'p95_ms' => $p95ByNotificationClass[$class] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{
     *   notification_class:string,
     *   hash:string,
     *   totals: array{total:int,total_ms:float,min_ms:float|null,max_ms:float|null,avg_ms:float|null,p95_ms:float|null},
     *   buckets: list<array{bucket:string,count:int,avg_duration:float|null,p95_duration:float|null}>,
     *   sends: list<array{id:string,channel:string,source_type:string|null,source_label:string|null,duration_ms:int|null,occurred_at:string|null}>
     * }|null
     */
    public function notificationDetail(Project $project, TimeRange $range, EnvironmentFilter $environments, string $hash): ?array
    {
        $notificationClass = NotificationSend::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->distinct()
            ->pluck('notification_class')
            ->first(fn (string $value) => sha1($value) === $hash);

        if ($notificationClass === null) {
            return null;
        }

        $summary = $this->summary($project, $range, $environments, $notificationClass);

        $sends = NotificationSend::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->where('notification_class', $notificationClass)
            ->whereBetween('occurred_at', [$range->from, $range->to])
            ->orderByDesc('occurred_at')
            ->limit(200)
            ->get([
                'id',
                'channel',
                'source_type',
                'source_label',
                'duration_ms',
                'occurred_at',
            ])
            ->map(fn (NotificationSend $row) => [
                'id' => $row->id,
                'channel' => $row->channel,
                'source_type' => $row->source_type,
                'source_label' => $row->source_label,
                'duration_ms' => $row->duration_ms,
                'occurred_at' => $row->occurred_at?->toIso8601String(),
            ])
            ->all();

        return [
            'notification_class' => $notificationClass,
            'hash' => $hash,
            'totals' => $summary['totals'],
            'buckets' => $summary['buckets'],
            'sends' => $sends,
        ];
    }

    /**
     * @return Builder<NotificationSend>
     */
    private function baseQuery(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $notificationClass = null): Builder
    {
        $query = NotificationSend::query()
            ->where('project_id', $project->id)
            ->tap($environments->apply(...))
            ->whereBetween('occurred_at', [$range->from, $range->to]);

        if ($notificationClass !== null) {
            $query->where('notification_class', $notificationClass);
        }

        return $query;
    }

    /**
     * @return list<array{bucket:string,count:int,avg_duration:float|null,p95_duration:float|null}>
     */
    private function buckets(Project $project, TimeRange $range, EnvironmentFilter $environments, ?string $notificationClass = null): array
    {
        return TimeSeries::buckets($this->baseQuery($project, $range, $environments, $notificationClass), $range, [
            'count' => 'COUNT(*)',
        ], 'duration_ms');
    }
}
