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
            ->missing('summary')
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 5)));
});

it('filters requests by status class', function (?string $status, int $total) {
    $this->get(route('projects.requests.index', [$this->project, 'status' => $status]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.status', $status)
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', $total))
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
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 5)));
});

it('caches the stats for each filter combination', function () {
    $this->get(route('projects.requests.index', [$this->project, 'status' => 'server_error']))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 1)));

    Trace::query()->delete();

    $this->get(route('projects.requests.index', [$this->project, 'status' => 'server_error']))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 1)));

    $this->get(route('projects.requests.index', [$this->project, 'status' => 'success']))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 0)));
});

it('keeps the other stats cached when only the selected route changes', function () {
    $this->get(route('projects.requests.index', $this->project))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 5)));

    Trace::query()->delete();

    $this->get(route('projects.requests.index', [$this->project, 'route_method' => 'GET', 'route_uri' => '/orders']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('routes.0.total', 5)
            ->where('routeDetail', null)
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 5)));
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
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 6))
            ->has('routes', 2));

    $this->get(route('projects.requests.index', [$this->project, 'exclude_health_checks' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.exclude_health_checks', true)
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 5))
            ->has('routes', 1)
            ->where('routes.0.uri', '/orders'));
});

it('drills down to one user\'s client errors in one environment', function () {
    $environment = $this->project->environments()->sole();

    foreach (['user-1' => 404, 'user-2' => 403] as $userIdentifier => $statusCode) {
        Trace::factory()->count(2)->create([
            'project_id' => $this->project->id,
            'environment_id' => $environment->id,
            'method' => 'POST',
            'uri' => '/checkout',
            'status_code' => $statusCode,
            'user_identifier' => $userIdentifier,
            'occurred_at' => now()->subHours(12),
        ]);
    }

    $this->get(route('projects.requests.index', [
        $this->project,
        'user_id' => 'user-1',
        'env' => [$environment->slug],
        'status' => 'client_error',
    ]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.user_id', 'user-1')
            ->loadDeferredProps(fn (AssertableInertia $deferred) => $deferred->where('summary.totals.total', 2))
            ->has('routes', 1)
            ->where('routes.0.uri', '/checkout'));
});
