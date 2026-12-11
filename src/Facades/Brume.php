<?php

namespace Brume\Facades;

use Brume\BrumeManager;
use Brume\Contracts\Renderable;
use Brume\Permissions\Catalog;
use Closure;
use Illuminate\Support\Facades\Facade;
use Inertia\Response;

/**
 * @method static Response render(Renderable $page)
 * @method static Response page(string $component, array $props = [])
 * @method static void toast(string $type, string $message)
 * @method static Catalog permissions()
 * @method static void log(string $event, array $context = [])
 * @method static mixed setting(string $key, mixed $default = null)
 * @method static array settings()
 * @method static void settingsForm(Closure $fn)
 * @method static string url(string $path = '/')
 *
 * @see BrumeManager
 */
class Brume extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BrumeManager::class;
    }
}
