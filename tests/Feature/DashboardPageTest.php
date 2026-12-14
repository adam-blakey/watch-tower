<?php

use App\Models\Project;
use App\Models\Trace;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]));

    $this->project = Project::factory()->create();
    $environment = $this->project->environments()->sole();

    foreach (['/orders', '/up'] as $uri) {
        Trace::factory()->create([
            'project_id' => $this->project->id,
            'environment_id' => $environment->id,
            'method' => 'GET',
            'uri' => $uri,
            'status_code' => 200,
            'occurred_at' => now()->subHours(12),
        ]);
    }
});

it('excludes health checks when asked', function (string $range) {
    // The week range reads from the rollups once they have run, which count health checks too.
    $this->artisan('watch:rollup')->assertSuccessful();

    $this->get(route('projects.dashboard', [$this->project, 'range' => $range]))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred
            ->where('stats.activity.requests.total', 2)
            ->where('stats.activity.buckets', fn ($buckets) => collect($buckets)->sum('success') === 2)));

    $this->get(route('projects.dashboard', [$this->project, 'range' => $range, 'exclude_health_checks' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred
            ->where('stats.activity.requests.total', 1)
            ->where('stats.activity.buckets', fn ($buckets) => collect($buckets)->sum('success') === 1)));
})->with(['24h', '7d']);

it('caches the stats with and without health checks separately', function () {
    $this->get(route('projects.dashboard', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('stats.activity.requests.total', 2)));
    $this->get(route('projects.dashboard', [$this->project, 'exclude_health_checks' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('stats.activity.requests.total', 1)));

    Trace::query()->delete();

    // An empty value clears the remembered filter.
    $this->get(route('projects.dashboard', [$this->project, 'exclude_health_checks' => '']))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('stats.activity.requests.total', 2)));

    $this->get(route('projects.dashboard', [$this->project, 'exclude_health_checks' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('stats.activity.requests.total', 1)));
});
