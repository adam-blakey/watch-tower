<?php

namespace App\Providers;

use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\Compilers\BladeCompiler;
use Symfony\Component\Mime\Address;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Inertia registers its `inertia::` Blade components through the Blade
     * facade. `php artisan optimize` runs route:cache, which boots a second
     * app and repoints the facades at it, so view:cache then compiles without
     * the namespace. Registering it on the resolved compiler itself avoids that.
     */
    public function register(): void
    {
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->componentNamespace('Inertia\\View\\Components', 'inertia');
        });
    }

    public function boot(): void
    {
        $this->configureDefaults();
        $this->registerGates();
        $this->registerRouteBindings();
        $this->configureRateLimiting();
        $this->logSentMail();
    }

    /**
     * Record every email the app sends (issue alerts, password resets, ...)
     * in the application log, whatever the mailer. Only the envelope is
     * logged: bodies can carry reset links and other secrets.
     */
    protected function logSentMail(): void
    {
        Event::listen(function (MessageSent $event): void {
            $message = $event->message;

            Log::info('Mail sent', [
                'to' => array_map(fn (Address $address): string => $address->getAddress(), $message->getTo()),
                'subject' => $message->getSubject(),
                'mailable' => $event->data['__laravel_mailable'] ?? null,
                'notification' => $event->data['__laravel_notification'] ?? null,
            ]);
        });
    }

    /**
     * Register the named limiters used by the ingest API routes.
     *
     * `ingest` is keyed on the project set by the auth middleware, so it must
     * run after it. `agent-auth` is keyed on the client IP and runs before
     * auth, so guessed environment tokens are throttled too.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('ingest', function (Request $request): Limit {
            $project = $request->attributes->get('watch_project');

            return $this->ingestLimit(
                (int) config('watch.ingest.rate_limit_per_minute'),
                $project instanceof Project ? 'project:'.$project->id : 'ip:'.$request->ip(),
            );
        });

        RateLimiter::for('agent-auth', fn (Request $request): Limit => $this->ingestLimit(
            (int) config('watch.ingest.agent_auth_per_minute'),
            'ip:'.$request->ip(),
        ));
    }

    /**
     * Build a per-minute limit that answers 429 in the shape of the endpoint
     * being throttled. A limit of zero or less disables throttling.
     */
    protected function ingestLimit(int $maxAttempts, string $key): Limit
    {
        if ($maxAttempts <= 0) {
            return Limit::none();
        }

        return Limit::perMinute($maxAttempts)
            ->by($key)
            ->response(function (Request $request, array $headers): JsonResponse {
                $body = $request->routeIs('api.nightwatch.*')
                    ? ['message' => 'Too many requests', 'stop' => false]
                    : ['error' => 'Too many requests.'];

                return response()->json($body, 429, $headers);
            });
    }

    protected function registerRouteBindings(): void
    {
        Route::model('admin', User::class);
    }

    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        Markdown::withSecuredEncoding();

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    protected function registerGates(): void
    {
        Gate::before(fn (User $user) => $user->isSuperAdmin() ? true : null);

        Gate::define('manage-admins', fn (User $user) => $user->isSuperAdmin());

        Gate::define('manage-projects', fn (User $user) => $user->isSuperAdmin());

        Gate::define('view-project', fn (User $user, Project $project) => $user->isSuperAdmin()
            || $project->admins()->whereKey($user->getKey())->exists());
    }
}
