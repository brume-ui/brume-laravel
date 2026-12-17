<?php

namespace Brume\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/** Select an admin once at bootstrap. Never use an HTTP parameter to choose a database. */
final class AppProfile
{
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
            'cache.prefix' => 'brume_'.$key.'_',
        ]);
    }
}
