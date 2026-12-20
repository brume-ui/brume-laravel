<?php

namespace Brume\Tests;

use Brume\BrumeServiceProvider;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\OperationLog\OperationLogger;
use Brume\Support\Assets;
use Illuminate\Database\Migrations\Migrator;
use Mews\Captcha\CaptchaServiceProvider;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use WithWorkbench;

    protected function setUp(): void
    {
        parent::setUp();

        HandleBrumeRequests::flushState();
        OperationLogger::flushState();
        Assets::$manifestPath = __DIR__.'/fixtures/manifest.json';
    }

    protected function getPackageProviders($app): array
    {
        // A host app gets mews/captcha's provider by package discovery; Testbench does not discover dev packages.
        return [BrumeServiceProvider::class, ...(class_exists(CaptchaServiceProvider::class) ? [CaptchaServiceProvider::class] : [])];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));
        // Brume's Inertia pages live in the brume-ui packages, not in this repo.
        $app['config']->set('inertia.testing.ensure_pages_exist', false);
        // Enforce foreign keys like the workbench's own SQLite connection and MySQL do.
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        // CI selects mysql or pgsql explicitly. Local runs default to SQLite.
        $driver = getenv('BRUME_TEST_DB');
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            // Testbench runs this after provider registration. Respect an explicit host profile.
            if (! $app['config']->get('brume.app')) {
                $app['config']->set('database.default', $driver);
            }
            $app['config']->set("database.connections.$driver", [
                ...$app['config']->get("database.connections.$driver"),
                'url' => null,
                'host' => getenv('DB_HOST') ?: '127.0.0.1',
                'port' => getenv('DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
                'database' => getenv('DB_DATABASE') ?: 'brume_test',
                'username' => getenv('DB_USERNAME') ?: ($driver === 'pgsql' ? 'postgres' : 'root'),
                'password' => getenv('DB_PASSWORD') ?: '',
            ]);
        }
        // Test-only tables, migrated with the workbench's by RefreshDatabase.
        $app->afterResolving('migrator', fn (Migrator $migrator) => $migrator->path(__DIR__.'/database/migrations'));
    }
}
