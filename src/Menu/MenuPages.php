<?php

namespace Brume\Menu;

use Brume\Facades\Brume;
use Brume\Grid\GridRouteRegistrar;
use Brume\Permissions\Catalog;
use Brume\Permissions\CatalogBuilder;
use Illuminate\Routing\Route;

/**
 * The pages a menu item of type `page` may point at, keyed by permission key: the list page of a resource, grid or page group, or a plain
 * route that declares a key. Parameter routes, `->menu(false)` routes and routes without a catalog key are not listed. Several listable
 * routes on one key: the first registered wins, so give a second page on a shared key `->menu(false)` or link to it instead.
 *
 * Built from the route actions only, once per instance, so it works the same under route:cache.
 */
final class MenuPages
{
    /** @var array<string, array{label: string, url: string}>|null */
    private ?array $pages = null;

    /** @param  iterable<Route>|null  $routes  defaults to the router's routes */
    public function __construct(private ?iterable $routes = null, private ?Catalog $catalog = null) {}

    /**
     * @return array<string, array{label: string, url: string}> in route registration order
     */
    public function all(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }

        $catalog = $this->catalog ?? Brume::permissions();
        $pages = [];

        foreach ($this->routes ?? app('router')->getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                continue;
            }

            $action = $route->getAction();
            if (($action[CatalogBuilder::MENU] ?? true) === false) {
                continue;
            }

            $isPage = ($action[GridRouteRegistrar::ACTION_KEY] ?? null) === 'page';
            if (! $isPage && ! (isset($action[CatalogBuilder::KEY]) && ! isset($action[CatalogBuilder::GROUP]))) {
                continue;
            }

            $key = $catalog->keyForRoute($route);
            $resource = $key === null ? null : $catalog->resource($key);
            if ($key === null || $resource === null || isset($pages[$key])) {
                continue;
            }

            $pages[$key] = ['label' => $resource['label'], 'url' => '/'.ltrim($route->uri(), '/')];
        }

        return $this->pages = $pages;
    }

    public function url(string $key): ?string
    {
        return $this->all()[$key]['url'] ?? null;
    }

    /** The key of the page at a url: the full path or the path without the Brume prefix; the query string and a trailing slash are ignored. */
    public function keyForUrl(string $url): ?string
    {
        $path = '/'.trim((string) parse_url($url, PHP_URL_PATH), '/');

        foreach ($this->all() as $key => $page) {
            if ($page['url'] === $path || Brume::url($path) === $page['url']) {
                return $key;
            }
        }

        return null;
    }

    /** @return array<string, string> key => label, for the editor's select */
    public function options(): array
    {
        return array_map(fn (array $page) => $page['label'], $this->all());
    }
}
