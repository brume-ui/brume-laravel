<?php

namespace Brume\Extensions;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireExtension
{
    public function handle(Request $request, Closure $next, string $key): Response
    {
        abort_unless(app(Registry::class)->enabled($key), 404);

        return $next($request);
    }
}
