<?php

namespace Brume\Menu;

use Brume\Facades\Brume;
use Brume\Models\MenuItem;
use Brume\Permissions\CatalogBuilder;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Turns the menu config (`brume.menu`) into `brume_menu` rows, replacing whatever is there. Run by the migration that creates the
 * table and by `brume:menu-import`. A relative url (no query string or fragment) that is a listed page becomes a `page` item,
 * any other url a `link` as written (keeping the `brumePermission` of the route it reaches), an item with children a `group`;
 * an entry that is not an array is skipped with a warning. The package's own pages the config left out are appended under
 * 系統管理 so an upgrade never loses them.
 */
final class MenuImporter
{
    private const SYSTEM_TITLE = 'brume::menu.system';

    /**
     * @param  list<array<string, mixed>>|null  $config  defaults to config('brume.menu')
     * @return list<string> translated warnings, one per skipped or adjusted item
     */
    public function import(?array $config = null): array
    {
        $config ??= (array) config('brume.menu', []);
        // Built from the routes registered right now, with its own catalog: the shared MenuPages and the manager's catalog are
        // cached per instance, and importing (on migrate, early) must not freeze them before every route is registered.
        $pages = new MenuPages(null, CatalogBuilder::build(app('router')->getRoutes()->getRoutes()));
        $warnings = [];

        (new MenuItem)->getConnection()->transaction(function () use ($config, $pages, &$warnings) {
            MenuItem::query()->delete();

            $roots = 0;

            foreach (array_values($config) as $item) {
                if (! is_array($item)) {
                    $warnings[] = __('brume::menu.import_invalid', ['type' => get_debug_type($item)]);

                    continue;
                }
                $title = (string) ($item['title'] ?? '');
                if (! is_array($item['children'] ?? null)) {
                    $this->create($this->row($item, $pages), null, ++$roots);

                    continue;
                }

                if (isset($item['url'])) {
                    $warnings[] = __('brume::menu.import_group_url', ['title' => $title]);
                }
                $group = $this->create(['type' => 'group', 'title' => $title, 'icon' => $item['icon'] ?? null], null, ++$roots);

                $order = 0;
                foreach (array_values($item['children']) as $child) {
                    if (! is_array($child)) {
                        $warnings[] = __('brume::menu.import_invalid', ['type' => get_debug_type($child)]);

                        continue;
                    }
                    if (is_array($child['children'] ?? null)) {
                        $warnings[] = __('brume::menu.import_nested', ['title' => (string) ($child['title'] ?? '')]);

                        continue;
                    }
                    $this->create($this->row($child, $pages), $group->id, ++$order);
                }
            }

            $this->appendMissingPackagePages($pages);
        });

        return $warnings;
    }

    /**
     * Appends each listed package page (`brume.*`) that no `page` item targets yet, enabled or not, as the last children of the
     * first root group titled 系統管理 (created last among the roots when there is none). Keyed on the target, so running it
     * again appends nothing. Used by import() and by the migrations that bring a new package page to an existing menu.
     *
     * @param  MenuPages|null  $pages  defaults to the pages of the routes registered right now
     * @return int how many items were appended
     */
    public function appendMissingPackagePages(?MenuPages $pages = null): int
    {
        $pages ??= new MenuPages(null, CatalogBuilder::build(app('router')->getRoutes()->getRoutes()));

        return (new MenuItem)->getConnection()->transaction(function () use ($pages) {
            $present = MenuItem::query()->where('type', 'page')->whereNotNull('target')->pluck('target')->flip();
            $missing = array_values(array_filter(array_keys($pages->all()), fn (string $key) => str_starts_with($key, 'brume.') && ! $present->has($key)));
            if ($missing === []) {
                return 0;
            }

            $group = MenuItem::query()->where('type', 'group')->whereNull('parent_id')->where('title', self::SYSTEM_TITLE)
                ->orderByRaw($this->wrapped('order').' is null')->orderBy('order')->orderBy('id')->first()
                ?? $this->create(['type' => 'group', 'title' => self::SYSTEM_TITLE, 'icon' => 'settings'], null, $this->nextOrder(null));
            foreach ($missing as $key) {
                $this->create(['type' => 'page', 'title' => $this->rawLabel($pages, $key), 'target' => $key], $group->id, $this->nextOrder($group->id));
            }

            return count($missing);
        });
    }

    /** After the largest order among the siblings under $parentId, or unnumbered (sorted last by id) when a sibling is. */
    private function nextOrder(?int $parentId): ?int
    {
        $siblings = MenuItem::query()->where('parent_id', $parentId);

        return (clone $siblings)->whereNull('order')->exists() ? null : (int) (clone $siblings)->max('order') + 1;
    }

    private function wrapped(string $column): string
    {
        return (new MenuItem)->getConnection()->getQueryGrammar()->wrap($column);
    }

    /** @return array<string, mixed> */
    private function row(array $item, MenuPages $pages): array
    {
        $row = ['type' => 'link', 'title' => (string) ($item['title'] ?? ''), 'icon' => $item['icon'] ?? null];
        $url = isset($item['url']) ? (string) $item['url'] : null;
        if ($url === null) {
            return $row;
        }

        // A path written without its leading slash ('orders') is relative like '/orders' was in the config menu.
        if (! preg_match('#^([a-z][a-z0-9+.-]*:|/)#i', $url)) {
            $url = '/'.$url;
        }
        // Only a plain relative path becomes a page: a query string or fragment would be lost on a page item, and an absolute
        // url may point at another host that happens to share the path.
        $plain = str_starts_with($url, '/') && ! str_starts_with($url, '//') && strpbrk($url, '?#') === false;
        $key = $plain ? $pages->keyForUrl($url) : null;
        if ($key !== null) {
            return [...$row, 'type' => 'page', 'target' => $key];
        }

        return [...$row, 'target' => $url, 'permission' => $this->permissionOf($url)];
    }

    /** The label as declared on the page's route (a translation key stays a key, so it follows the locale); the translated label otherwise. */
    private function rawLabel(MenuPages $pages, string $key): string
    {
        $uri = ltrim((string) $pages->url($key), '/');
        foreach (app('router')->getRoutes()->get('GET') as $route) {
            if ($route->uri() === $uri && is_string($label = $route->getAction(CatalogBuilder::LABEL))) {
                return $label;
            }
        }

        return $pages->all()[$key]['label'];
    }

    /** The `brumePermission` of the plain route a relative url reaches, or null (absolute urls and unmarked routes have none). */
    private function permissionOf(string $url): ?string
    {
        if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $url)) {
            return null;
        }

        try {
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
            // Both forms: relative to the Brume prefix (as config writes it) or already carrying it.
            foreach (array_unique([Brume::url($path), '/'.ltrim($path, '/')]) as $candidate) {
                $request = Request::create('http://localhost'.$candidate, 'GET');
                $route = collect(app('router')->getRoutes()->get('GET'))
                    ->first(fn (Route $route) => ! $route->isFallback && $route->matches($request));
                $permission = $route?->getAction(CatalogBuilder::PERMISSION);
                if (is_string($permission)) {
                    return $permission;
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function create(array $attributes, ?int $parentId, ?int $order): MenuItem
    {
        return MenuItem::create([...$attributes, 'parent_id' => $parentId, 'order' => $order]);
    }
}
