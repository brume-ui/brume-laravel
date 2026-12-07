<?php

namespace Brume\Permissions;

use Illuminate\Routing\Route;

/** The permission catalog: every resource Brume knows and the abilities it can be granted. */
final class Catalog
{
    /**
     * @param  list<array{key: string, label: string, abilities: list<array{key: string, label?: string}>}>  $resources
     * @param  array<string, string>  $routeKeys  route group token => resource key
     */
    public function __construct(private array $resources, private array $routeKeys = [])
    {
        $this->resources = array_values($resources);
    }

    /** @return array{resources: list<array{key: string, label: string, abilities: list<array{key: string, label?: string}>}>} */
    public function toArray(): array
    {
        return ['resources' => array_map(self::translated(...), $this->resources)];
    }

    /**
     * A label written as a translation key (it has "::", e.g. `brume::menu.users`) reads in the current locale. Routes keep the plain key, so
     * route:cache stores a string and each request's locale applies when the catalog is read.
     *
     * @param  array{key: string, label: string, abilities: list<array{key: string, label?: string}>}  $resource
     * @return array{key: string, label: string, abilities: list<array{key: string, label?: string}>}
     */
    private static function translated(array $resource): array
    {
        if (str_contains($resource['label'], '::') && is_string($label = __($resource['label']))) {
            $resource['label'] = $label;
        }

        return $resource;
    }

    /**
     * Every permission name in the catalog, in matrix order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->resources as $resource) {
            foreach ($resource['abilities'] as $ability) {
                $names[] = $resource['key'].'.'.$ability['key'];
            }
        }

        return $names;
    }

    /** Whether `<resource key>.<ability>` is in the catalog. */
    public function has(string $name): bool
    {
        $dot = strrpos($name, '.');
        if ($dot === false || ($resource = $this->resource(substr($name, 0, $dot))) === null) {
            return false;
        }

        return in_array(substr($name, $dot + 1), array_column($resource['abilities'], 'key'), true);
    }

    /** @return array{key: string, label: string, abilities: list<array{key: string, label?: string}>}|null */
    public function resource(string $key): ?array
    {
        foreach ($this->resources as $resource) {
            if ($resource['key'] === $key) {
                return self::translated($resource);
            }
        }

        return null;
    }

    /** The resource key a Brume route belongs to, or null for a route that declares none. */
    public function keyForRoute(Route $route): ?string
    {
        $action = $route->getAction();
        $token = $action[CatalogBuilder::GROUP] ?? null;

        return ($token !== null ? ($this->routeKeys[$token] ?? null) : null) ?? $action[CatalogBuilder::KEY] ?? null;
    }
}
