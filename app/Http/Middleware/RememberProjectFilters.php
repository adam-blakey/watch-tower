<?php

namespace App\Http\Middleware;

use App\Models\Project;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the page header filters of a project in the session, so they follow the user from page to page.
 */
class RememberProjectFilters
{
    public const KEYS = ['env', 'range', 'exclude_health_checks', 'user_id'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->route('project');

        if (! $request->isMethod('GET') || ! $project instanceof Project) {
            return $next($request);
        }

        foreach (self::KEYS as $key) {
            $sessionKey = "filters.{$project->id}.{$key}";

            // Only `env` is a list; drop malformed values instead of remembering them.
            if ($key !== 'env' && is_array($request->query($key))) {
                $request->query->remove($key);
            }

            if ($request->query->has($key)) {
                // An explicit empty value (e.g. `env=` for all environments) clears the remembered one.
                $request->filled($key)
                    ? $request->session()->put($sessionKey, $request->query($key))
                    : $request->session()->forget($sessionKey);
            } elseif ($request->session()->has($sessionKey)) {
                $request->query->set($key, $request->session()->get($sessionKey));
            }
        }

        return $next($request);
    }
}
