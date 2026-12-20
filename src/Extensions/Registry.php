<?php

namespace Brume\Extensions;

use Brume\BrumeManager;
use Brume\Menu\MenuBuilder;
use Brume\Menu\MenuPages;
use Brume\Models\MenuItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;

final class Registry
{
    public function resolve(string $key): Extension
    {
        $class = config('brume.extensions', [])[$key] ?? null;
        if (! preg_match('/^[a-z][a-z0-9_-]{0,99}$/D', $key) || ! is_string($class) || ! is_subclass_of($class, Extension::class)) {
            throw new InvalidArgumentException("Unknown Brume extension: {$key}");
        }
        $extension = app($class);
        if ($extension->version() < 1) {
            throw new LogicException('An extension version must be a positive integer.');
        }

        return $extension;
    }

    public function routes(): void
    {
        foreach (array_keys(config('brume.extensions', [])) as $key) {
            $extension = $this->resolve($key);
            Route::prefix("extensions/{$key}")->name("brume.extensions.{$key}.")
                ->middleware(['brume.auth', RequireExtension::class.':'.$key, 'brume.authorize'])
                ->group(fn () => $extension->routes());
        }
    }

    public function enabled(string $key): bool
    {
        if (! isset(config('brume.extensions', [])[$key])) {
            return false;
        }

        return DB::table('brume_extensions')->where('name', $key)
            ->where('version', $this->resolve($key)->version())->where('enabled', true)->exists();
    }

    public function change(string $key, string $action): void
    {
        $extension = $this->resolve($key);
        DB::transaction(function () use ($key, $extension, $action) {
            $query = DB::table('brume_extensions')->where('name', $key);
            $state = (clone $query)->lockForUpdate()->first();
            if ($action === 'install') {
                if ($state !== null) {
                    throw new LogicException('Already installed.');
                }
                DB::table('brume_extensions')->insert(['name' => $key, 'version' => 0, 'created_at' => now(), 'updated_at' => now()]);
                $state = (clone $query)->first();
            }
            if ($state === null) {
                throw new LogicException('Install the extension first.');
            }
            $version = (int) $state->version;
            $enabled = (bool) $state->enabled;
            $ids = json_decode($state->menu_ids ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            switch ($action) {
                case 'install':
                case 'update':
                    if ($version > $extension->version()) {
                        throw new LogicException('Rollback with the previous code still installed.');
                    }
                    while ($version < $extension->version()) {
                        $extension->up(++$version);
                    }
                    break;
                case 'uninstall':
                    if ($enabled || $version > $extension->version()) {
                        throw new LogicException('Disable first and use code supporting this revision.');
                    }
                    $this->removeMenus($ids);
                    while ($version > 0) {
                        $extension->down($version--);
                    }
                    $query->delete();

                    return;
                case 'rollback':
                    if ($enabled || $version < 1 || $version > $extension->version()) {
                        throw new LogicException('Disable first and use code supporting this revision.');
                    }
                    $extension->down($version--);
                    break;
                case 'enable':
                    if ($version !== $extension->version()) {
                        throw new LogicException('Update the extension first.');
                    }
                    $enabled = true;
                    break;
                case 'disable':
                    $enabled = false;
                    break;
                case 'menu':
                    if (! $enabled || $version !== $extension->version()) {
                        throw new LogicException('Enable the current version first.');
                    }
                    break;
                default:
                    throw new InvalidArgumentException("Unknown extension action: {$action}");
            }
            if ($enabled) {
                $ids = $this->syncMenus($key, $extension->menu(), $ids);
            }
            if (in_array($action, ['enable', 'disable'], true)) {
                foreach ($ids as $target => $id) {
                    $item = $this->ownedMenu($target, $id);
                    if ($item !== null && $item->enabled !== $enabled && ! $item->update(['enabled' => $enabled])) {
                        throw new LogicException('Unable to update extension menu item.');
                    }
                }
            }
            $query->update(['version' => $version, 'enabled' => $enabled, 'menu_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });
        app(MenuBuilder::class)->flush();
    }

    /** Only manage rows created by this installation. Host pages stay independent. */
    private function syncMenus(string $key, array $menu, array $ids): array
    {
        $this->removeMenus(array_diff_key($ids, $menu));
        $owned = [];
        $prefix = rtrim(app(BrumeManager::class)->url("extensions/{$key}"), '/').'/';
        foreach ($menu as $target => $title) {
            if (! is_string($target) || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 255) {
                throw new LogicException('Invalid extension menu entry.');
            }
            $url = app(MenuPages::class)->url($target);
            if ($url === null || ! str_starts_with($url.'/', $prefix)) {
                throw new LogicException("Unknown extension page: {$target}");
            }
            if (isset($ids[$target]) && $this->ownedMenu($target, $ids[$target]) !== null) {
                $owned[$target] = $ids[$target];

                continue;
            }
            if (MenuItem::query()->where('type', 'page')->where('target', $target)->exists()) {
                continue;
            }
            $item = MenuItem::query()->create(['type' => 'page', 'title' => $title, 'target' => $target, 'enabled' => true]);
            if (! $item->exists || $item->getKey() === null || $item->type !== 'page' || $item->target !== $target) {
                throw new LogicException('Unable to create extension menu item.');
            }
            $owned[$target] = $item->getKey();
        }

        return $owned;
    }

    /** Check ownership byte-for-byte even on case-insensitive databases. */
    private function ownedMenu(string $target, int|string $id): ?MenuItem
    {
        $item = MenuItem::query()->whereKey($id)->lockForUpdate()->first();

        return $item?->type === 'page' && $item->target === $target ? $item : null;
    }

    private function removeMenus(array $ids): void
    {
        foreach ($ids as $target => $id) {
            $item = $this->ownedMenu($target, $id);
            if ($item === null) {
                continue;
            }
            if ($item->children()->exists()) {
                throw new LogicException('Move child menu items before removing their extension page.');
            }
            if (! $item->delete()) {
                throw new LogicException('Unable to remove extension menu item.');
            }
        }
    }
}
