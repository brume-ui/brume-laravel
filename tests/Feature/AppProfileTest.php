<?php

namespace Brume\Tests\Feature;

use Brume\Support\AppProfile;
use Brume\Tests\TestCase;
use Illuminate\Support\Facades\DB;

final class AppProfileTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        // Profiles come from the host config, before the package registers its guard.
        $app['config']->set([
            'database.connections.sales' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'brume.app' => 'sales',
            'brume.apps.sales' => [
                'connection' => 'sales',
                'routes' => __DIR__.'/../fixtures/host-routes.php',
                'disk' => 'sales-assets',
                'temp_disk' => 'sales-temp',
            ],
        ]);

        return parent::getPackageProviders($app);
    }

    public function test_config_cache_rebootstrap_preserves_profile_namespaces(): void
    {
        $config = clone app('config');
        $config->set([
            'brume.apps.sales.prefix' => 'staff/sales',
            'cache.stores.special' => ['driver' => 'redis', 'prefix' => 'custom_'],
        ]);
        AppProfile::apply($config);
        $paths = $config->get('cache.stores.file');
        AppProfile::apply($config);
        self::assertSame('/staff/sales', $config->get('session.path'));
        self::assertSame('brume_sales_custom_', $config->get('cache.stores.special.prefix'));
        self::assertSame($paths, $config->get('cache.stores.file'));
    }

    public function test_boots_the_selected_routes_guard_and_connection(): void
    {
        self::assertSame('sales', DB::getDefaultConnection());
        self::assertSame('sales-assets', config('brume.uploads.disk'));
        self::assertSame('sales-temp', config('brume.uploads.temp_disk'));
        self::assertSame('brume_sales', config('auth.guards.brume_sales.provider'));
        self::assertSame('brume_sales_session', config('session.cookie'));
        $this->get('/sales/host-fixture')->assertRedirect('/sales/login');
        $this->get('/admin/host-fixture')->assertNotFound();
    }
}
