<?php

use Brume\BrumeServiceProvider;
use Brume\Dashboard\Dashboard;
use Brume\Facades\Brume;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Menu\MenuImporter;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Order;

beforeEach(function () {
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
    // The package default (儀表板, 系統管理 without 選單, whose page arrives with the menu editor) plus project items: a resource,
    // an unmarked route, an external link.
    $default = (require dirname(__DIR__, 3).'/config/brume.php')['menu'];
    $default[1]['children'] = array_slice($default[1]['children'], 0, 2);
    config(['brume.menu' => [
        ...$default,
        ['title' => '訂單', 'icon' => 'receipt', 'url' => '/orders'],
        ['title' => '報表', 'url' => '/reports'],
        ['title' => '說明', 'url' => 'https://example.com/help'],
        ['title' => '工具', 'children' => [['title' => '稽核', 'url' => '/audit']]],
    ]]);
    // The menu is read from the table (the migration imported the package default before these routes existed).
    app(MenuImporter::class)->import(config('brume.menu'));
});

/** @return array{menu: list<array<string, mixed>>, breadcrumbs: list<array<string, mixed>>} */
function menuProps(string $uri = '/admin'): array
{
    $props = test()->get($uri)->assertOk()->viewData('page')['props']['brume'];

    return ['menu' => $props['menu'], 'breadcrumbs' => $props['breadcrumbs']];
}

/** @return list<string> top-level titles, children as "group/child" */
function menuTitles(array $items, string $prefix = ''): array
{
    $titles = [];
    foreach ($items as $item) {
        $titles[] = $prefix.$item['title'];
        $titles = [...$titles, ...menuTitles($item['children'] ?? [], $item['title'].'/')];
    }

    return $titles;
}

it('shows a super admin every item', function () {
    $this->actingAs(brumeUser(), 'brume');

    expect(menuTitles(menuProps()['menu']))->toBe(['儀表板', '系統管理', '系統管理/管理員', '系統管理/角色', '訂單', '報表', '說明', '工具', '工具/稽核']);
});

it('omits the 系統管理 group, unmarked routes and resources the role lacks', function () {
    $this->actingAs(brumeUserWith(['ledger.view']), 'brume');

    expect(menuTitles(menuProps()['menu']))->toBe(['儀表板', '說明']);
});

it('keeps only the pages the role may open, groups included', function () {
    $this->actingAs(brumeUserWith(['brume.users.view', 'orders.view', 'audit.view']), 'brume');

    expect(menuTitles(menuProps()['menu']))->toBe(['儀表板', '系統管理', '系統管理/管理員', '訂單', '說明', '工具', '工具/稽核']);
});

it('keeps breadcrumbs working for a page the role may open', function () {
    $this->actingAs(brumeUserWith(['orders.view']), 'brume');

    expect(array_column(menuProps('/admin/orders')['breadcrumbs'], 'title'))->toBe(['儀表板', '訂單']);
});

it('translates the built-in pages\' catalog labels when the catalog is read', function () {
    app()->setLocale('en');
    expect(Brume::permissions()->resource('brume.users')['label'])->toBe('Admins')
        ->and(Brume::permissions()->toArray()['resources'][1]['label'])->toBe('Roles');

    app()->setLocale('zh_CN');
    expect(Brume::permissions()->resource('brume.users')['label'])->toBe('管理员');

    app()->setLocale('zh_TW');
    expect(Brume::permissions()->resource('brume.roles')['label'])->toBe('角色');
});

it('matches menu urls without touching the current request\'s route parameters', function () {
    $first = Order::factory()->create();
    Order::factory()->create();
    $captured = null;
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth', 'brume.authorize'])
        ->group(function () use (&$captured) {
            Route::get('things/{thing}', function (Order $thing) use (&$captured) {
                $captured = request()->route();

                return Dashboard::make('Thing');
            })->brumePermission('orders.view');
        });
    app('router')->getRoutes()->refreshNameLookups();
    config(['brume.menu' => [['title' => '另一筆', 'url' => '/things/2']]]);
    app(MenuImporter::class)->import(config('brume.menu'));
    $this->actingAs(brumeUser(), 'brume');

    $menu = menuProps("/admin/things/{$first->id}")['menu'];

    // The importer appends the package's own pages (系統管理) that the config left out.
    expect(array_column($menu, 'title'))->toBe(['另一筆', '系統管理'])
        ->and($captured->parameter('thing'))->toBeInstanceOf(Order::class)
        ->and($captured->parameter('thing')->is($first))->toBeTrue();
});
