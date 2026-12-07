<?php

namespace Brume\Http\Middleware;

use Brume\Facades\Brume;
use Brume\Grid\GridRouteRegistrar;
use Brume\Http\ErrorResponse;
use Brume\Metrics\Metric;
use Brume\Pages\ErrorPage;
use Brume\Permissions\Permissions;
use Brume\Resource\ResourceRouteRegistrar;
use Brume\Widgets\Fragment;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * `brume.authorize`, on the project route group after `brume.auth`: refuses a request whose route
 * needs a permission the signed-in user lacks (spec §5.2). Pages answer the 403 error page; JSON
 * calls (`_brume` endpoints, forms, uploads, fragments, metric ranges) a 403 ErrorResponse.
 */
class Authorize
{
    public function __construct(private Permissions $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $user = Auth::guard(config('brume.auth.guard'))->user();

        if ($route instanceof Route && $user !== null && $this->allowed($user, $this->permissions->requiredFor($route, $request))) {
            return $next($request);
        }

        return $this->forbidden($request);
    }

    /** @param  list<string>|null  $required */
    protected function allowed(Authenticatable $user, ?array $required): bool
    {
        if ($this->permissions->isDisabled($user)) {
            return false;
        }
        if ($required === null) {
            return $this->permissions->isSuper($user);
        }

        foreach ($required as $name) {
            if (! $this->permissions->allows($user, $name)) {
                return false;
            }
        }

        return true;
    }

    protected function forbidden(Request $request): Response
    {
        $page = ErrorPage::forbidden();

        $response = $this->wantsJson($request)
            ? ErrorResponse::make($page->title(), $page->status())
            : Brume::render($page)->toResponse($request)->setStatusCode($page->status());

        if ($request->hasHeader('X-Brume-Form') || $request->route()?->getAction(ResourceRouteRegistrar::ACTION_KEY) !== null) {
            $response->setVary('X-Brume-Form', false);
        }
        if ($request->hasHeader(Metric::HEADER)) {
            $response->setVary(Metric::HEADER, false);
        }

        return $response;
    }

    protected function wantsJson(Request $request): bool
    {
        return $request->hasHeader('X-Brume-Form')
            || $request->hasHeader(Metric::HEADER)
            || $request->hasHeader(Fragment::HEADER)
            || GridRouteRegistrar::isEndpointRequest($request)
            || $request->route()?->getAction('brume_resource_upload') === true
            || ($request->expectsJson() && ! $request->hasHeader('X-Inertia'));
    }
}
