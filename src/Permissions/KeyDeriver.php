<?php

namespace Brume\Permissions;

/** Route URI to permission key: relative to the Brume prefix, `{parameters}` dropped, `/` to `.`, lower-case. */
final class KeyDeriver
{
    /** Resource key: one or more dot-separated segments. */
    public const KEY = '/^[a-z][a-z0-9_-]*(\.[a-z][a-z0-9_-]*)*$/';

    /** Ability key: one segment. */
    public const ABILITY = '/^[a-z][a-z0-9_-]*$/';

    /** Full permission name: at least two segments. */
    public const NAME = '/^[a-z][a-z0-9_-]*(\.[a-z][a-z0-9_-]*)+$/';

    public const BUILT_IN = ['view', 'create', 'update', 'delete', 'export'];

    public static function derive(string $uri, ?string $prefix = null): string
    {
        $prefix = trim($prefix ?? (string) config('brume.route.prefix'), '/');
        $uri = trim($uri, '/');

        if ($prefix !== '' && ($uri === $prefix || str_starts_with($uri, $prefix.'/'))) {
            $uri = trim(substr($uri, strlen($prefix)), '/');
        }

        $segments = array_filter(
            explode('/', $uri),
            fn (string $segment) => $segment !== '' && ! str_contains($segment, '{'),
        );

        return strtolower(implode('.', $segments));
    }
}
