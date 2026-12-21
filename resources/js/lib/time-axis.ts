const TARGET_LABELS = 7;

function dateKey(ms: number): string {
    return new Date(ms).toDateString();
}

function formatClock(ms: number): string {
    return new Date(ms).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

function formatDay(ms: number): string {
    return new Date(ms).toLocaleDateString([], {
        day: 'numeric',
        month: 'short',
    });
}

/**
 * Picks the x-axis ticks for evenly spaced chart buckets (milliseconds,
 * oldest first). Every bucket that starts a new local date gets a tick, labelled
 * with the date; when dates change too often to label each one, the ones in
 * between keep an unlabelled tick. The remaining space is filled with clock
 * times about a seventh of the chart apart.
 */
export function chooseTimeTicks(times: number[]): {
    ticks: number[];
    labels: Map<number, string>;
} {
    const labels = new Map<number, string>();

    if (times.length === 0) {
        return { ticks: [], labels };
    }

    const gap = (times[times.length - 1] - times[0]) / TARGET_LABELS;
    const dayStarts = times.filter(
        (time, i) => i > 0 && dateKey(time) !== dateKey(times[i - 1]),
    );

    let lastLabelled = -Infinity;

    for (const time of dayStarts) {
        if (time - lastLabelled >= gap) {
            labels.set(time, formatDay(time));
            lastLabelled = time;
        }
    }

    for (const time of times) {
        const clear = [...labels.keys()].every(
            (labelled) => Math.abs(time - labelled) >= gap,
        );

        if (clear) {
            labels.set(time, formatClock(time));
        }
    }

    const ticks = [...new Set([...dayStarts, ...labels.keys()])].sort(
        (a, b) => a - b,
    );

    return { ticks, labels };
}

/**
 * XAxis props for a category chart whose points carry their bucket's ISO 8601
 * start in `time`.
 */
export function timeAxis(points: { time: string }[]) {
    const isoByTime = new Map(
        points.map((point) => [new Date(point.time).getTime(), point.time]),
    );
    const { ticks, labels } = chooseTimeTicks([...isoByTime.keys()]);

    return {
        ticks: ticks.map((time) => isoByTime.get(time)!),
        interval: 0 as const,
        tickFormatter: (iso: string) =>
            labels.get(new Date(iso).getTime()) ?? '',
    };
}

/**
 * XAxis props for a numeric chart plotted against bucket start times in
 * milliseconds, spanning every bucket.
 */
export function numericTimeAxis(buckets: string[]) {
    const times = buckets.map((iso) => new Date(iso).getTime());
    const { ticks, labels } = chooseTimeTicks(times);

    return {
        domain: [times[0] ?? 0, times[times.length - 1] ?? 0],
        ticks,
        interval: 0 as const,
        tickFormatter: (ms: number) => labels.get(ms) ?? '',
    };
}

/** Tooltip label for a bucket: its date and start time. */
export function formatBucketTime(label: unknown): string {
    return new Date(label as string | number).toLocaleString([], {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}
