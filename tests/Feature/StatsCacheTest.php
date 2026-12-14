<?php

use App\Models\Project;
use App\Models\Trace;
use App\Models\TraceQuery;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]));
    $this->project = Project::factory()->create();

    $trace = Trace::factory()->create(['project_id' => $this->project->id, 'occurred_at' => now()->subHour()]);

    foreach (['select * from users', 'select * from orders'] as $sql) {
        TraceQuery::factory()->create([
            'project_id' => $this->project->id,
            'trace_id' => $trace->id,
            'sql' => $sql,
            'connection_name' => 'mysql',
            'duration_ms' => 10,
            'occurred_at' => now()->subHour(),
        ]);
    }
});

it('keeps each stat of a page for its own filters', function () {
    $this->get(route('projects.queries.index', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.totals.total', 2)
            ->where('queries.total', 2));

    TraceQuery::query()->delete();

    $this->get(route('projects.queries.index', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.totals.total', 2)
            ->where('queries.total', 2)
            ->where('queries.data.0.sql', fn (string $sql) => str_starts_with($sql, 'select')));

    $this->get(route('projects.queries.index', [$this->project, 'search' => 'users']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.totals.total', 2)
            ->where('queries.total', 0));
});

it('loads the dashboard stats after the page', function () {
    $this->get(route('projects.dashboard', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('stats')
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('stats.activity.requests.total', 1)));
});
