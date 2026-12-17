<?php

namespace Brume\Extensions;

use Brume\BrumeManager;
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
                    foreach ($extension->menu() as $target => $title) {
                        $url = app(MenuPages::class)->url($target);
                        $prefix = rtrim(app(BrumeManager::class)->url("extensions/{$key}"), '/').'/';
                        if ($url === null || ! str_starts_with($url.'/', $prefix)) {
                            throw new LogicException("Unknown extension page: {$target}");
                        }
                        if (isset($ids[$target]) && MenuItem::query()->whereKey($ids[$target])->where('target', $target)->exists()) {
                            continue;
                        }
                        if (MenuItem::query()->where('type', 'page')->where('target', $target)->exists()) {
                            continue;
                        }
                        $ids[$target] = MenuItem::query()->create(['type' => 'page', 'title' => $title, 'target' => $target, 'enabled' => true])->getKey();
                    }
                    break;
                default:
                    throw new InvalidArgumentException("Unknown extension action: {$action}");
            }
            if (in_array($action, ['enable', 'disable'], true)) {
                foreach ($ids as $target => $id) {
                    MenuItem::query()->whereKey($id)->where('type', 'page')->where('target', $target)->update(['enabled' => $enabled]);
                }
            }
            $query->update(['version' => $version, 'enabled' => $enabled, 'menu_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });
    }
}
