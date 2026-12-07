<?php

namespace Brume\Permissions;

use Illuminate\Routing\Route;
use InvalidArgumentException;

/** Writes permission metadata into route actions as plain strings and arrays, so `route:cache` can store it. */
final class RouteMeta
{
    /**
     * @param  iterable<Route>  $routes
     * @param  array<string, mixed>  $meta
     */
    public static function set(iterable $routes, array $meta): void
    {
        foreach ($routes as $route) {
            $route->setAction([...$route->getAction(), ...$meta]);
        }
    }

    /**
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function abilities(array $abilities): array
    {
        foreach ($abilities as $ability) {
            if (! in_array($ability, ['create', 'update', 'delete', 'export'], true)) {
                throw new InvalidArgumentException("abilities() 只接受 create、update、delete、export，收到「{$ability}」。自訂動作請改用 permissions()。");
            }
        }

        return array_values(array_unique($abilities));
    }

    /**
     * @param  array<string, string>  $custom
     * @return array<string, string>
     */
    public static function custom(array $custom): array
    {
        foreach ($custom as $ability => $label) {
            if (! preg_match(KeyDeriver::ABILITY, (string) $ability) || ! is_string($label) || $label === '') {
                throw new InvalidArgumentException("permissions() 的動作「{$ability}」格式不正確：動作 key 要小寫英文字母開頭、不含點，並附上非空的標籤。");
            }
        }

        return $custom;
    }

    public static function group(): string
    {
        return bin2hex(random_bytes(6));
    }
}
