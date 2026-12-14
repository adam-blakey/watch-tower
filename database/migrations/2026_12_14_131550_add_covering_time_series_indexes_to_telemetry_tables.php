<?php

use App\Watch\Databases;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = Databases::TELEMETRY;

    /**
     * The columns the pages filter on and read from the busiest tables, after the project, the time and the
     * environment. With them all in one index the database answers totals, chart buckets and percentiles from the
     * index alone instead of reading each row. The index replaces the narrower `(project_id, occurred_at)` one, which
     * it starts with; `trace_queries` never had that one.
     *
     * @var array<string, list<string>>
     */
    private const INDEXES = [
        'traces' => ['is_stub', 'status_code', 'duration_ms'],
        'trace_queries' => ['duration_ms'],
        'cache_events' => ['operation', 'succeeded'],
        'outgoing_requests' => ['status_code', 'duration_ms'],
    ];

    public function up(): void
    {
        $schema = Schema::connection(Databases::TELEMETRY);

        if ($schema->getConnection()->pretending()) {
            return;
        }

        foreach (self::INDEXES as $table => $columns) {
            if ($schema->hasIndex($table, "{$table}_series_index")) {
                continue;
            }

            $schema->table($table, function (Blueprint $blueprint) use ($table, $columns): void {
                $blueprint->index(['project_id', 'occurred_at', 'environment_id', ...$columns], "{$table}_series_index");
            });

            $narrow = collect($schema->getIndexes($table))->firstWhere('columns', ['project_id', 'occurred_at']);

            if ($narrow !== null) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($narrow['name']));
            }
        }
    }

    public function down(): void
    {
        $schema = Schema::connection(Databases::TELEMETRY);

        foreach (array_keys(self::INDEXES) as $table) {
            $schema->table($table, function (Blueprint $blueprint) use ($table): void {
                if ($table !== 'trace_queries') {
                    $blueprint->index(['project_id', 'occurred_at']);
                }

                $blueprint->dropIndex("{$table}_series_index");
            });
        }
    }
};
