<?php

use Brume\BrumeServiceProvider;
use Brume\Extensions\Extension;
use Brume\Extensions\Registry;
use Brume\Menu\MenuBuilder;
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

    public ?int $failDown = null;

    public bool $invalidMenu = false;

    public function version(): int
    {
        return $this->revision;
    }

    public function routes(): void
    {
        Route::get('summary', fn () => 'summary ok')->permissionKey('ext_summary')->label('Summary');
        Route::get('report', fn () => 'report ok')->permissionKey('ext_reports')->label('Reports');
    }

    public function menu(): array
    {
        return ['ext_reports' => 'Reports'] + ($this->revision >= 2 ? ['ext_summary' => 'Summary'] : [])
            + ($this->invalidMenu ? ['brume.users' => 'Foreign'] : []);
    }

    public function up(int $revision): void
    {
        $this->changes[] = $revision;
        DB::table('brume_settings')->insert(['key' => "reports.$revision", 'value' => json_encode($revision)]);
        if ($this->fail) {
            DB::table('brume_extensions')->where('name', 'reports')->update(['version' => 99]);
            throw new RuntimeException('failed');
        }
    }

    public function down(int $revision): void
    {
        $this->changes[] = -$revision;
        DB::table('brume_settings')->where('key', "reports.$revision")->delete();
        if ($this->failDown === $revision) {
            throw new RuntimeException('Down failed');
        }
    }
}

function reportExtension(): TestReportExtension
{
    config(['brume.extensions' => ['reports' => TestReportExtension::class]]);
    $extension = new TestReportExtension;
    app()->instance(TestReportExtension::class, $extension);
    $provider = app()->getProvider(BrumeServiceProvider::class);
    (fn () => $this->registerRoutes())->call($provider);
    app('router')->getRoutes()->refreshNameLookups();
    test()->actingAs(brumeUser(), 'brume');

    return $extension;
}

it('gates extension routes and imports its menu just once', function () {
    reportExtension();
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
    $extension = reportExtension();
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

it('upgrades, downgrades, uninstalls and reinstalls the report extension with automatic menus', function () {
    $extension = reportExtension();
    $url = '/admin/extensions/reports/report';
    $menu = fn () => collect(app(MenuBuilder::class)->itemsFor(auth('brume')->user()))->pluck('url')->all();
    $run = fn ($action) => $this->artisan("brume:extension $action reports")->assertSuccessful();
    $run('install');
    $this->artisan('brume:extension install reports')->assertFailed();
    expect($menu())->not->toContain($url);
    $run('enable');
    expect($menu())->toContain($url);
    $this->get($url)->assertOk();
    $this->artisan('brume:extension uninstall reports')->assertFailed();
    $extension->revision = 2;
    $this->get($url)->assertNotFound();
    expect($menu())->not->toContain($url);
    $run('update');
    $this->get($url)->assertOk();
    expect($menu())->toContain($url, '/admin/extensions/reports/summary');
    $run('disable');
    $run('rollback');
    $this->get($url)->assertNotFound();
    $this->artisan('brume:extension enable reports')->assertFailed();
    $extension->revision = 1;
    $run('enable');
    $this->get($url)->assertOk();
    $this->assertDatabaseMissing('brume_menu', ['target' => 'ext_summary']);
    $run('disable');
    $run('uninstall');
    $this->get($url)->assertNotFound();
    $this->assertDatabaseMissing('brume_extensions', ['name' => 'reports']);
    $this->assertDatabaseMissing('brume_menu', ['target' => 'ext_reports']);
    $this->assertDatabaseMissing('brume_settings', ['key' => 'reports.1']);
    $extension->revision = 2;
    $run('install');
    $this->get($url)->assertNotFound();
    $run('enable');
    $this->get($url)->assertOk();
    expect($extension->changes)->toBe([1, 2, -2, -1, 1, 2])
        ->and(MenuItem::whereIn('target', ['ext_reports', 'ext_summary'])->count())->toBe(2);
});

it('rolls back report data, menus and registry state on a failed update or uninstall', function () {
    $extension = reportExtension();
    $registry = app(Registry::class);
    $registry->change('reports', 'install');
    $registry->change('reports', 'enable');
    $extension->revision = 2;
    $extension->invalidMenu = true;
    expect(fn () => $registry->change('reports', 'update'))->toThrow(LogicException::class, 'Unknown extension page');
    $this->assertDatabaseMissing('brume_menu', ['target' => 'ext_summary']);
    $this->assertDatabaseMissing('brume_settings', ['key' => 'reports.2']);
    $this->assertDatabaseHas('brume_extensions', ['name' => 'reports', 'version' => 1, 'enabled' => true]);
    $extension->invalidMenu = false;
    $registry->change('reports', 'update');
    $registry->change('reports', 'disable');
    $extension->failDown = 1;
    expect(fn () => $registry->change('reports', 'uninstall'))->toThrow(RuntimeException::class, 'Down failed');
    $this->assertDatabaseHas('brume_extensions', ['name' => 'reports', 'version' => 2, 'enabled' => false]);
    foreach ([1, 2] as $version) {
        $this->assertDatabaseHas('brume_settings', ['key' => "reports.$version"]);
    }
    expect(MenuItem::whereIn('target', ['ext_reports', 'ext_summary'])->count())->toBe(2);
    $extension->failDown = null;
    $registry->change('reports', 'uninstall');
    expect($extension->changes)->toBe([1, 2, 2, -2, -1, -2, -1]);
});

it('keeps host pages and repurposed rows and refuses to orphan menu children', function () {
    $extension = reportExtension();
    $extension->revision = 2;
    $host = MenuItem::create(['type' => 'page', 'target' => 'ext_reports', 'title' => 'Host']);
    $registry = app(Registry::class);
    $registry->change('reports', 'install');
    $registry->change('reports', 'enable');
    $summary = MenuItem::where('target', 'ext_summary')->sole();
    $child = MenuItem::create(['type' => 'link', 'title' => 'Other', 'target' => '/other', 'parent_id' => $summary->id]);
    $registry->change('reports', 'disable');
    expect($host->fresh()->enabled)->toBeTrue();
    expect(fn () => $registry->change('reports', 'uninstall'))->toThrow(LogicException::class, 'Move child');
    expect($child->fresh()->parent_id)->toBe($summary->id);
    $summary->update(['type' => 'group', 'title' => 'Local group']);
    $registry->change('reports', 'uninstall');
    expect($summary->fresh()->title)->toBe('Local group')->and($host->fresh()->title)->toBe('Host');
});

it('aborts activation atomically if a menu observer vetoes the second insert', function () {
    $extension = reportExtension();
    $extension->revision = 2;
    $registry = app(Registry::class);
    $registry->change('reports', 'install');
    $veto = true;
    MenuItem::creating(function (MenuItem $item) use (&$veto) {
        if ($veto && $item->target === 'ext_summary') {
            return false;
        }
    });
    expect(fn () => $registry->change('reports', 'enable'))->toThrow(LogicException::class, 'Unable to create');
    expect($registry->enabled('reports'))->toBeFalse()
        ->and(MenuItem::whereIn('target', ['ext_reports', 'ext_summary'])->count())->toBe(0);
    $this->get('/admin/extensions/reports/report')->assertNotFound();
    $veto = false;
    $registry->change('reports', 'enable');
    expect(MenuItem::whereIn('target', ['ext_reports', 'ext_summary'])->count())->toBe(2);
    $this->get('/admin/extensions/reports/report')->assertOk();
});

it('preserves a custom title and leaves retargeted pages alone on resync and uninstall', function () {
    reportExtension();
    $registry = app(Registry::class);
    $registry->change('reports', 'install');
    $registry->change('reports', 'enable');
    $original = MenuItem::where('target', 'ext_reports')->sole();
    $original->update(['title' => 'Local title']);
    $registry->change('reports', 'menu');
    expect($original->fresh()->title)->toBe('Local title');
    $original->update(['target' => 'ext_other']);
    $registry->change('reports', 'disable');
    expect($original->fresh()->enabled)->toBeTrue();
    $registry->change('reports', 'enable');
    expect(MenuItem::where('target', 'ext_reports')->sole()->id)->not->toBe($original->id);
    $registry->change('reports', 'disable');
    $registry->change('reports', 'uninstall');
    expect($original->fresh()->target)->toBe('ext_other');
    $this->assertDatabaseMissing('brume_menu', ['target' => 'ext_reports']);
});

it('hides unreachable report pages in the HTTP shell without taking over a host menu', function () {
    $extension = reportExtension();
    $host = MenuItem::create(['type' => 'page', 'target' => 'ext_reports', 'title' => 'Host reports', 'enabled' => true]);
    $before = $host->fresh()->getAttributes();
    $url = '/admin/extensions/reports/report';
    $shell = fn () => array_column($this->get('/admin')->assertOk()->viewData('page')['props']['brume']['menu'], 'url');
    $registry = app(Registry::class);
    $registry->change('reports', 'install');
    expect($shell())->not->toContain($url);
    $registry->change('reports', 'enable');
    expect($shell())->toContain($url);
    $extension->revision = 2;
    expect($shell())->not->toContain($url);
    $registry->change('reports', 'update');
    expect($shell())->toContain($url);
    $registry->change('reports', 'disable');
    expect($shell())->not->toContain($url);
    $registry->change('reports', 'enable');
    expect($shell())->toContain($url);
    $registry->change('reports', 'disable');
    $registry->change('reports', 'uninstall');
    expect($shell())->not->toContain($url)
        ->and($host->fresh()->getAttributes())->toBe($before);
});
