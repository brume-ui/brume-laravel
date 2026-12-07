<?php

namespace Brume\Permissions;

use Brume\Grid\GridRouteRegistrar;
use Brume\Resource\Resource;
use Illuminate\Routing\Route;
use LogicException;
use ReflectionClass;

/** Reads the permission metadata off Brume routes and folds it into a Catalog. */
final class CatalogBuilder
{
    public const GROUP = 'brume_permission_group';

    public const KEY = 'brume_permission_key';

    public const LABEL = 'brume_permission_label';

    public const ABILITIES = 'brume_permission_abilities';

    public const CUSTOM = 'brume_permission_custom';

    public const PERMISSION = 'brume_permission';

    public const PACKAGE = 'brume_package';

    public const MENU = 'brume_menu';

    /** @param  iterable<Route>  $routes */
    public static function build(iterable $routes): Catalog
    {
        /** @var array<string, array{routes: list<Route>, page: Route}> $groups */
        $groups = [];
        $declared = [];
        $plain = 0;

        foreach ($routes as $route) {
            $action = $route->getAction();
            $token = $action[self::GROUP] ?? null;

            if ($token !== null) {
                $groups[$token]['routes'][] = $route;
                if (($action[GridRouteRegistrar::ACTION_KEY] ?? null) === 'page') {
                    $groups[$token]['page'] = $route;
                }
            } elseif (isset($action[self::KEY])) {
                $groups['plain'.$plain++] = ['routes' => [$route], 'page' => $route];
            }

            if (isset($action[self::PERMISSION])) {
                $declared[] = $route;
            }
        }

        /** @var array<string, array<string, mixed>> $entries */
        $entries = [];
        $routeKeys = [];

        foreach ($groups as $token => $group) {
            $page = $group['page'] ?? $group['routes'][0];
            $action = $page->getAction();
            $explicit = $action[self::KEY] ?? null;
            $package = ($action[self::PACKAGE] ?? false) === true;
            $key = $explicit ?? KeyDeriver::derive($page->uri());

            self::assertKey($key, $page, $package, $explicit === null);

            $entry = &$entries[$key];
            $entry ??= ['key' => $key, 'implicit' => null, 'label' => null, 'name' => null, 'builtIn' => [], 'custom' => []];

            if ($explicit === null) {
                if ($entry['implicit'] !== null) {
                    throw new LogicException("兩個路由推導出同一個權限 key「{$key}」：「{$entry['implicit']}」與「{$page->uri()}」。請用 ->permissionKey() 為其中一個指定 key，或讓兩者共用同一個 key。");
                }
                $entry['implicit'] = $page->uri();
            }

            $isResource = isset($action['brume_resource']);
            $builtIn = ['view', ...($isResource ? KeyDeriver::BUILT_IN : ($action[self::ABILITIES] ?? []))];
            $entry['builtIn'] = array_merge($entry['builtIn'], $builtIn);
            $entry['label'] ??= $action[self::LABEL] ?? null;
            $entry['name'] ??= self::resourceName($page);

            foreach (self::attributes($page) as $ability => $label) {
                $entry['custom'][$ability] ??= $label;
            }
            foreach ($action[self::CUSTOM] ?? [] as $ability => $label) {
                $entry['custom'][$ability] ??= $label;
            }

            $routeKeys[$token] = $key;
            unset($entry);
        }

        foreach ($declared as $route) {
            $name = $route->getAction(self::PERMISSION);
            $package = ($route->getAction(self::PACKAGE) ?? false) === true;

            if (! is_string($name) || ! preg_match(KeyDeriver::NAME, $name)) {
                throw new LogicException('權限名稱「'.(is_string($name) ? $name : get_debug_type($name))."」格式不正確（路由「{$route->uri()}」）：要像 orders.refund，至少兩段、全小寫英文字母開頭。");
            }
            if (! $package && str_starts_with($name, 'brume.')) {
                throw new LogicException("權限名稱「{$name}」使用了保留的 brume. 開頭（路由「{$route->uri()}」），這個前綴留給套件本身使用。");
            }

            $dot = strrpos($name, '.');
            $resource = substr($name, 0, $dot);
            $ability = substr($name, $dot + 1);

            if (in_array($ability, KeyDeriver::BUILT_IN, true)) {
                $entry = &$entries[$resource];
                $entry ??= ['key' => $resource, 'implicit' => null, 'label' => null, 'name' => null, 'builtIn' => [], 'custom' => []];
                // Every ability implies view (spec §5.1), so a resource made here always has it.
                array_push($entry['builtIn'], 'view', $ability);
                $entry['label'] ??= $route->getAction(self::LABEL);
                unset($entry);
            }
        }

        $resources = [];
        foreach ($entries as $entry) {
            $abilities = [];
            foreach (KeyDeriver::BUILT_IN as $ability) {
                if (in_array($ability, $entry['builtIn'], true)) {
                    $abilities[] = ['key' => $ability];
                }
            }
            foreach ($entry['custom'] as $ability => $label) {
                if (! in_array($ability, KeyDeriver::BUILT_IN, true)) {
                    $abilities[] = ['key' => $ability, 'label' => $label];
                }
            }
            $resources[] = [
                'key' => $entry['key'],
                'label' => $entry['label'] ?? ($entry['name'] !== null && $entry['name'] !== '' ? $entry['name'] : $entry['key']),
                'abilities' => $abilities,
            ];
        }

        return new Catalog($resources, $routeKeys);
    }

    private static function assertKey(string $key, Route $page, bool $package, bool $derived): void
    {
        if ($key === '') {
            throw new LogicException("路由「{$page->uri()}」推導不出權限 key，請用 ->permissionKey() 指定。");
        }
        if (! preg_match(KeyDeriver::KEY, $key)) {
            $how = $derived ? '推導出的' : '指定的';
            throw new LogicException("路由「{$page->uri()}」{$how}權限 key「{$key}」格式不正確：要小寫英文字母開頭，只含英數、底線、連字號，段與段以點分隔。");
        }
        if (! $package && str_starts_with($key, 'brume.')) {
            throw new LogicException("路由「{$page->uri()}」的權限 key「{$key}」使用了保留的 brume. 開頭，這個前綴留給套件本身使用，請改用 ->permissionKey() 指定其他 key。");
        }
    }

    private static function resourceName(Route $route): ?string
    {
        $class = $route->getControllerClass();
        if ($class === null || ! is_subclass_of($class, Resource::class)) {
            return null;
        }

        $property = (new ReflectionClass($class))->getProperty('name');
        $value = $property->getDefaultValue();

        return is_string($value) ? $value : null;
    }

    /** @return array<string, string> */
    private static function attributes(Route $route): array
    {
        $class = $route->getControllerClass();
        if ($class === null || ! class_exists($class)) {
            return [];
        }

        $custom = [];
        for ($reflection = new ReflectionClass($class); $reflection !== false; $reflection = $reflection->getParentClass()) {
            foreach ($reflection->getAttributes(Permission::class) as $attribute) {
                $permission = $attribute->newInstance();
                if (! preg_match(KeyDeriver::ABILITY, $permission->ability)) {
                    throw new LogicException("{$reflection->getName()} 的 #[Permission] 動作「{$permission->ability}」格式不正確（路由「{$route->uri()}」）：動作 key 要小寫英文字母開頭、不含點。");
                }
                $custom[$permission->ability] ??= $permission->label;
            }
        }

        return $custom;
    }
}
