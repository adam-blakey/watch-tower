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

    foreach ([200, 302, 404, 422, 500] as $statusCode) {
        Trace::factory()->create([
            'project_id' => $this->project->id,
            'environment_id' => $environment->id,
            'method' => 'GET',
            'uri' => '/orders',
            'status_code' => $statusCode,
            'occurred_at' => now()->subHours(12),
        ]);
    }
});

it('defaults to the last 24 hours', function () {
    $this->get(route('projects.requests.index', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedRange', '24h')
            ->where('summary.totals.total', 5));
});

it('filters requests by status class', function (?string $status, int $total) {
    $this->get(route('projects.requests.index', [$this->project, 'status' => $status]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.status', $status)
            ->where('summary.totals.total', $total)
            ->where('routes.0.total', $total));
})->with([
    'success' => ['success', 2],
    'client errors' => ['client_error', 2],
    'server errors' => ['server_error', 1],
]);

it('ignores an unknown status', function () {
    $this->get(route('projects.requests.index', [$this->project, 'status' => 'nope']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.status', null)
            ->where('summary.totals.total', 5));
});

it('caches the stats for each filter combination', function () {
    $this->get(route('projects.requests.index', [$this->project, 'status' => 'server_error']))->assertOk();

    Trace::query()->delete();

    $this->get(route('projects.requests.index', [$this->project, 'status' => 'server_error']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('summary.totals.total', 1));

    $this->get(route('projects.requests.index', [$this->project, 'status' => 'success']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('summary.totals.total', 0));
});

it('excludes health checks when asked', function () {
    Trace::factory()->create([
        'project_id' => $this->project->id,
        'environment_id' => $this->project->environments()->sole()->id,
        'method' => 'GET',
        'uri' => '/up',
        'status_code' => 200,
        'occurred_at' => now()->subHours(12),
    ]);

    $this->get(route('projects.requests.index', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.exclude_health_checks', false)
            ->where('summary.totals.total', 6)
            ->has('routes', 2));

    $this->get(route('projects.requests.index', [$this->project, 'exclude_health_checks' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.exclude_health_checks', true)
            ->where('summary.totals.total', 5)
            ->has('routes', 1)
            ->where('routes.0.uri', '/orders'));
});
