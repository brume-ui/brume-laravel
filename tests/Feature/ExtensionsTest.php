<?php

use Brume\BrumeServiceProvider;
use Brume\Extensions\Extension;
use Brume\Extensions\Registry;
use Brume\Models\MenuItem;
use Brume\Support\AppProfile;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

final class TestReportExtension extends Extension
{
    public int $revision = 1;

    public bool $fail = false;

    public array $changes = [];

    public function version(): int
    {
        return $this->revision;
    }

    public function routes(): void
    {
        Route::get('report', fn () => 'report ok')->permissionKey('ext_reports')->label('Reports');
    }

    public function menu(): array
    {
        return ['ext_reports' => 'Reports'];
    }

    public function up(int $revision): void
    {
        $this->changes[] = $revision;
        if ($this->fail) {
            DB::table('brume_extensions')->where('name', 'reports')->update(['version' => 99]);
            throw new RuntimeException('failed');
        }
    }

    public function down(int $revision): void
    {
        $this->changes[] = -$revision;
    }
}

it('gates extension routes and imports its menu just once', function () {
    config(['brume.extensions' => ['reports' => TestReportExtension::class]]);
    $provider = app()->getProvider(BrumeServiceProvider::class);
    (fn () => $this->registerRoutes())->call($provider);
    app('router')->getRoutes()->refreshNameLookups();
    $this->actingAs(brumeUser(), 'brume');
    $url = '/admin/extensions/reports/report';
    $this->get($url)->assertNotFound();
    $this->artisan('brume:extension install reports')->assertSuccessful();
    $this->get($url)->assertNotFound();
    $this->artisan('brume:extension enable reports')->assertSuccessful();
    $this->get($url)->assertOk()->assertSee('report ok');
    foreach ([1, 2] as $_) {
        $this->artisan('brume:extension menu reports')->assertSuccessful();
    }
    $menu = MenuItem::query()->where('target', 'ext_reports');
    expect($menu->count())->toBe(1);
    $this->artisan('brume:extension disable reports')->assertSuccessful();
    expect((bool) $menu->first()->enabled)->toBeFalse();
    $this->get($url)->assertNotFound();
    $this->artisan('brume:extension enable reports')->assertSuccessful();
    expect((bool) $menu->first()->enabled)->toBeTrue();
    $this->actingAs(brumeUser(['username' => 'restricted'], false), 'brume');
    $this->get($url)->assertForbidden();
});

it('applies revisions atomically and requires disabling before rollback', function () {
    config(['brume.extensions' => ['reports' => TestReportExtension::class]]);
    $extension = new TestReportExtension;
    app()->instance(TestReportExtension::class, $extension);
    $registry = app(Registry::class);
    $this->artisan('brume:extension install unknown')->assertFailed();
    $registry->change('reports', 'install');
    $registry->change('reports', 'enable');
    expect(fn () => $registry->change('reports', 'rollback'))->toThrow(LogicException::class);
    $extension->revision = 3;
    $extension->fail = true;
    expect($registry->enabled('reports'))->toBeFalse();
    expect(fn () => $registry->change('reports', 'update'))->toThrow(RuntimeException::class, 'failed');
    expect(DB::table('brume_extensions')->where('name', 'reports')->value('version'))->toBe(1);
    $extension->fail = false;
    $registry->change('reports', 'update');
    expect($registry->enabled('reports'))->toBeTrue();
    $registry->change('reports', 'disable');
    $registry->change('reports', 'rollback');
    expect($extension->changes)->toBe([1, 2, 2, 3, -3]);
    expect(fn () => $registry->change('reports', 'enable'))->toThrow(LogicException::class);
});

it('selects one configured admin per process and rejects unknown profiles', function () {
    $config = new Repository(config()->all());
    $config->set(['brume.app' => 'sales', 'brume.apps.sales' => ['connection' => 'salesdb', 'domain' => 'sales.test'], 'database.connections.salesdb' => ['driver' => 'sqlite']]);
    AppProfile::apply($config);
    expect($config->get('database.default'))->toBe('salesdb')
        ->and($config->get('brume.route.prefix'))->toBe('sales')
        ->and($config->get('brume.auth.guard'))->toBe('brume_sales')
        ->and($config->get('session.cookie'))->toBe('brume_sales_session')
        ->and($config->get('brume.routes.host'))->toBe(base_path('routes/brume-sales.php'));
    $config->set('brume.app', 'unknown');
    expect(fn () => AppProfile::apply($config))->toThrow(InvalidArgumentException::class);
});
