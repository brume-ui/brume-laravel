<?php

namespace Brume\Http\Middleware;

use Brume\Grid\GridRouteRegistrar;
use Brume\Http\ErrorResponse;
use Brume\Metrics\Metric;
use Brume\Permissions\Permissions;
use Brume\Resource\ResourceRouteRegistrar;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a user on the brume guard (not the project's default guard). Pages redirect to the
 * login; JSON requests (and form / metric range requests by their header) get a 401.
 */
class Authenticate
{
    /** Session key for the page to return to after login; separate from the host's url.intended. */
    public const INTENDED_KEY = 'brume.intended';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = config('brume.auth.guard');

        if (! Auth::guard($guard)->check()) {
            // A JSON call (the grid's `_brume` endpoints, a form or metric range request) gets a 401
            // ErrorResponse, not a login page.
            if ($request->hasHeader('X-Brume-Form') || $request->hasHeader(Metric::HEADER) || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return $this->vary($request, ErrorResponse::make(__('brume::auth.unauthenticated'), 401));
            }

            // Not a `_brume` endpoint (an expired session clicking 匯出): after login the user should
            // land on the list, not on a download.
            if ($request->isMethod('GET') && ! $request->expectsJson() && ! $this->isGridEndpoint($request)) {
                $request->session()->put(self::INTENDED_KEY, $request->fullUrl());
            }

            return $this->vary($request, redirect()->route('brume.login'));
        }

        $user = Auth::guard($guard)->user();

        // Through Permissions, so a host-configured brume.auth.model is checked too. Disabled, or no
        // longer allowed in by canAccessBrume(): signed out the same way.
        if ($user !== null && ! app(Permissions::class)->mayEnter($user)) {
            return $this->vary($request, $this->refuseDisabled($request, $guard));
        }

        Auth::shouldUse($guard);

        return $next($request);
    }

    /** Disabled (or refused by canAccessBrume()) while signed in: end the session now. Pages go to the login, XHR gets a 401. */
    protected function refuseDisabled(Request $request, string $guard): Response
    {
        Auth::guard($guard)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->hasHeader('X-Brume-Form') || $request->hasHeader(Metric::HEADER) || $request->header('X-Inertia') || $request->expectsJson()) {
            return ErrorResponse::make(__('brume::auth.unauthenticated'), 401);
        }

        return redirect()->route('brume.login');
    }

    protected function vary(Request $request, Response $response): Response
    {
        if ($request->hasHeader('X-Brume-Form') || $request->route()?->getAction(ResourceRouteRegistrar::ACTION_KEY) !== null) {
            $response->setVary('X-Brume-Form', false);
        }
        if ($request->hasHeader(Metric::HEADER)) {
            $response->setVary(Metric::HEADER, false);
        }

        return $response;
    }

    protected function isGridEndpoint(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route
            && ! in_array($route->getAction(GridRouteRegistrar::ACTION_KEY), [null, 'page'], true);
    }
}
