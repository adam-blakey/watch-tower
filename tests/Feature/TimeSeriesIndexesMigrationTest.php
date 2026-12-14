<?php

use App\Watch\Databases;
use Illuminate\Support\Facades\Schema;

it('replaces the time index of the busiest telemetry tables with one that covers the charts', function () {
    $schema = Schema::connection(Databases::TELEMETRY);
    $indexes = fn (string $table): array => collect($schema->getIndexes($table))->pluck('columns')->all();
    $migration = require glob(database_path('migrations/*_add_covering_time_series_indexes_to_telemetry_tables.php'))[0];

    foreach (['traces', 'trace_queries', 'cache_events', 'outgoing_requests'] as $table) {
        expect($schema->hasIndex($table, "{$table}_series_index"))->toBeTrue()
            ->and($indexes($table))->not->toContain(['project_id', 'occurred_at']);
    }

    $migration->down();

    expect($schema->hasIndex('traces', 'traces_series_index'))->toBeFalse()
        ->and($indexes('traces'))->toContain(['project_id', 'occurred_at'])
        ->and($indexes('trace_queries'))->not->toContain(['project_id', 'occurred_at']);

    $migration->up();
    $migration->up();

    expect($schema->hasIndex('traces', 'traces_series_index'))->toBeTrue()
        ->and($indexes('traces'))->not->toContain(['project_id', 'occurred_at']);
});
