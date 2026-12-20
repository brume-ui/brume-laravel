<?php

namespace Brume\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;

/** Select an admin once at bootstrap. Never use an HTTP parameter to choose a database. */
final class AppProfile
{
    /** Scope renderer preferences without changing stored draft and upload identifiers. */
    public static function rendererId(string $id): string
    {
        $profile = config('brume.app');

        return $profile === null || $profile === '' ? $id : $profile.':'.$id;
    }

    public static function apply(Repository $config): void
    {
        $key = $config->get('brume.app');
        if ($key === null || $key === '') {
            return;
        }
        $profiles = $config->get('brume.apps', []);
        if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_-]*$/D', $key) || ! isset($profiles[$key])) {
            throw new InvalidArgumentException('Unknown Brume app.');
        }
        $profile = $profiles[$key];
        $connection = $profile['connection'] ?? null;
        if (! is_string($connection) || ! isset($config->get('database.connections')[$connection])) {
            throw new InvalidArgumentException("Missing database connection for Brume app {$key}.");
        }
        $prefix = $profile['prefix'] ?? $key;
        $guard = $profile['guard'] ?? 'brume_'.$key;
        if (! is_string($prefix) || ! preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $prefix)
            || ! is_string($guard) || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $guard)) {
            throw new InvalidArgumentException("Invalid prefix or guard for Brume app {$key}.");
        }
        $config->set([
            'brume.name' => $profile['name'] ?? $key,
            'brume.route.prefix' => $prefix,
            'brume.route.domain' => $profile['domain'] ?? null,
            'brume.auth.guard' => $guard,
            'brume.auth.model' => $profile['model'] ?? $config->get('brume.auth.model'),
            'brume.auth.table' => $profile['table'] ?? $config->get('brume.auth.table'),
            'brume.auth.role_model' => $profile['role_model'] ?? $config->get('brume.auth.role_model'),
            'brume.uploads.disk' => $profile['disk'] ?? $config->get('brume.uploads.disk'),
            'brume.uploads.temp_disk' => $profile['temp_disk'] ?? $config->get('brume.uploads.temp_disk'),
            'brume.auth.username' => $profile['username'] ?? $config->get('brume.auth.username'),
            'brume.routes.host' => $profile['routes'] ?? base_path("routes/brume-{$key}.php"),
            'brume.menu' => $profile['menu'] ?? $config->get('brume.menu'),
            'brume.extensions' => $profile['extensions'] ?? [],
            'brume.uploads.connections' => [$connection],
            'database.default' => $connection,
            'session.cookie' => 'brume_'.$key.'_session',
            'session.path' => '/'.$prefix,
            'cache.prefix' => 'brume_'.$key.'_',
        ]);

        // FileStore hashes only the key. The cache prefix does not affect its files or locks.
        foreach ($config->get('cache.stores', []) as $name => $store) {
            if (($store['driver'] ?? null) === 'file') {
                foreach (['path', 'lock_path'] as $path) {
                    if (isset($store[$path])) {
                        $config->set("cache.stores.$name.$path", self::directory($store[$path], $key));
                    }
                }
            } elseif (isset($store['prefix'])) {
                $prefixKey = 'brume_'.$key.'_';
                if (! str_starts_with($store['prefix'], $prefixKey)) {
                    $config->set("cache.stores.$name.prefix", $prefixKey.$store['prefix']);
                }
            }
        }
        // A renamed cookie must not open the other application's session file.
        if ($config->get('session.driver') === 'file') {
            $directory = self::directory($config->get('session.files'), $key);
            (new Filesystem)->ensureDirectoryExists($directory, 0700);
            $config->set('session.files', $directory);
        }
    }

    private static function directory(string $base, string $key): string
    {
        $base = rtrim($base, '/'.DIRECTORY_SEPARATOR);
        $suffix = DIRECTORY_SEPARATOR.'brume-'.$key;

        return str_ends_with($base, $suffix) ? $base : $base.$suffix;
    }
}
