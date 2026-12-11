<?php

use Brume\BrumeServiceProvider;
use Brume\Menu\MenuBuilder;
use Brume\Menu\MenuImporter;
use Brume\Models\MenuItem;
use Brume\Permissions\Permissions;
use Brume\Support\Menu;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app()->setLocale('zh_TW');
    MenuItem::query()->delete(); // the migration imported the package default
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/menu-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
    $this->menuConfig = [
        ['title' => 'brume::menu.dashboard', 'icon' => 'layout-dashboard', 'url' => '/'],
        ['title' => '訂單', 'icon' => 'receipt', 'url' => '/orders'],
        ['title' => '報表', 'url' => '/reports'],
        ['title' => '說明', 'url' => 'https://example.com/help'],
        ['title' => '工具', 'children' => [['title' => '稽核', 'url' => '/audit']]],
        ['title' => 'brume::menu.system', 'icon' => 'settings', 'children' => [
            ['title' => 'brume::menu.users', 'icon' => 'users', 'url' => '/auth/users'],
            ['title' => 'brume::menu.roles', 'icon' => 'shield', 'url' => '/auth/roles'],
            ['title' => 'brume::menu.menu', 'icon' => 'list-tree', 'url' => '/auth/menu'],
            ['title' => 'brume::menu.logs', 'icon' => 'history', 'url' => '/auth/logs'],
            ['title' => 'brume::menu.settings', 'icon' => 'sliders-horizontal', 'url' => '/auth/settings'],
        ]],
    ];
    config(['brume.menu' => $this->menuConfig]);
});

function buildMenu(?Authenticatable $user): array
{
    return app(MenuBuilder::class)->itemsFor($user);
}

/** The batch 1 result: config straight through Support\Menu with the opens() filter. */
function batchOneMenu(?Authenticatable $user): array
{
    return (new Menu(config('brume.menu'), fn ($url) => app(Permissions::class)->opens($user, $url)))->items();
}

/** @return list<string> top-level titles, children as "group/child" */
function builtTitles(array $items, string $prefix = ''): array
{
    $titles = [];
    foreach ($items as $item) {
        $titles[] = $prefix.$item['title'];
        $titles = [...$titles, ...builtTitles($item['children'] ?? [], $item['title'].'/')];
    }

    return $titles;
}

function item(array $attributes): MenuItem
{
    return MenuItem::query()->create(['enabled' => true, ...$attributes]);
}

it('matches the config menu for a super admin', function () {
    app(MenuImporter::class)->import($this->menuConfig);
    $user = brumeUser();

    expect(buildMenu($user))->toBe(batchOneMenu($user))
        ->and(builtTitles(buildMenu($user)))->toContain('訂單', '系統管理/選單');
});

it('matches batch 1 filtering for support', function () {
    app(MenuImporter::class)->import($this->menuConfig);
    $user = brumeUserWith(['orders.view', 'audit.view']);

    expect(buildMenu($user))->toBe(batchOneMenu($user))
        // 選單 is the brume.menu page now: super only until granted, so 系統管理 has nothing left to show.
        ->and(builtTitles(buildMenu($user)))->toBe(['儀表板', '訂單', '說明', '工具', '工具/稽核']);
});

it('returns nothing when signed out', function () {
    app(MenuImporter::class)->import($this->menuConfig);

    expect(buildMenu(null))->toBe([]);
});

it('hides disabled items and empty groups', function () {
    $user = brumeUser();
    $on = item(['type' => 'group', 'title' => '開', 'order' => 1]);
    item(['type' => 'link', 'title' => '甲', 'target' => 'https://example.com/a', 'parent_id' => $on->id, 'order' => 1]);
    item(['type' => 'link', 'title' => '乙', 'target' => 'https://example.com/b', 'parent_id' => $on->id, 'order' => 2, 'enabled' => false]);
    $off = item(['type' => 'group', 'title' => '關', 'order' => 2, 'enabled' => false]);
    item(['type' => 'link', 'title' => '丙', 'target' => 'https://example.com/c', 'parent_id' => $off->id, 'order' => 1]);
    item(['type' => 'group', 'title' => '空', 'order' => 3]);
    $allOff = item(['type' => 'group', 'title' => '全關', 'order' => 4]);
    item(['type' => 'link', 'title' => '丁', 'target' => 'https://example.com/d', 'parent_id' => $allOff->id, 'enabled' => false]);

    expect(builtTitles(buildMenu($user)))->toBe(['開', '開/甲']);
});

it('shows a link with permission only to holders', function () {
    item(['type' => 'link', 'title' => '退款', 'target' => '/refunds', 'permission' => 'orders.refund', 'order' => 1]);

    expect(builtTitles(buildMenu(brumeUserWith(['orders.view', 'orders.refund']))))->toBe(['退款'])
        ->and(builtTitles(buildMenu(brumeUserWith(['orders.view']))))->toBe([])
        ->and(builtTitles(buildMenu(brumeUser())))->toBe(['退款'])
        ->and(buildMenu(brumeUser(['username' => 'x']))[0]['url'])->toBe('/admin/refunds');
});

it('also requires opening the route for a relative link with permission', function () {
    // /refunds needs orders.view + orders.refund at brume.authorize; /reports is an unmarked plain route (super only).
    item(['type' => 'link', 'title' => '退款', 'target' => '/refunds', 'permission' => 'orders.refund', 'order' => 1]);
    item(['type' => 'link', 'title' => '報表', 'target' => '/reports', 'permission' => 'orders.view', 'order' => 2]);
    item(['type' => 'link', 'title' => '外部', 'target' => 'https://example.com/x', 'permission' => 'orders.refund', 'order' => 3]);

    expect(builtTitles(buildMenu(brumeUserWith(['orders.refund']))))->toBe(['外部'])
        ->and(builtTitles(buildMenu(brumeUserWith(['orders.view', 'orders.refund']))))->toBe(['退款', '外部'])
        ->and(builtTitles(buildMenu(brumeUser())))->toBe(['退款', '報表', '外部']);
});

it('requires what brume.authorize checks for a page, not only its view', function () {
    item(['type' => 'page', 'title' => '銷售', 'target' => 'sales', 'order' => 1]);

    expect(builtTitles(buildMenu(brumeUserWith(['sales.view']))))->toBe([])
        ->and(builtTitles(buildMenu(brumeUserWith(['sales.view', 'sales.export']))))->toBe(['銷售'])
        ->and(builtTitles(buildMenu(brumeUser())))->toBe(['銷售']);
});

it('drops stored links the editor would refuse', function () {
    foreach (['javascript:alert(1)', '/\evil.com', '//evil.com', 'data:text/html,x', 'HTTPS://ok.example/a', '/fine'] as $i => $target) {
        item(['type' => 'link', 'title' => "t{$i}", 'target' => $target, 'order' => $i + 1]);
    }

    expect(buildMenu(brumeUser()))->toBe([
        ['title' => 't4', 'url' => 'HTTPS://ok.example/a'],
        ['title' => 't5', 'url' => '/admin/fine'],
    ]);
});

it('keeps a relative link without permission to who opens it', function () {
    item(['type' => 'link', 'title' => '未標記', 'target' => '/reports', 'order' => 1]);
    item(['type' => 'link', 'title' => '首頁', 'target' => '/', 'order' => 2]);
    $limited = brumeUserWith(['orders.view']);

    expect(builtTitles(buildMenu($limited)))->toBe(['首頁'])
        ->and(builtTitles(buildMenu(brumeUser())))->toBe(['未標記', '首頁']);
});

it('shows absolute links to everyone', function () {
    item(['type' => 'link', 'title' => '說明', 'target' => 'https://example.com/help', 'order' => 1]);

    expect(buildMenu(brumeUserWith([])))->toBe([['title' => '說明', 'url' => 'https://example.com/help']]);
});

it('shows a page to who has its view permission and hides one without a listed page', function () {
    item(['type' => 'page', 'title' => '訂單', 'target' => 'orders', 'icon' => 'receipt', 'order' => 1]);
    item(['type' => 'page', 'title' => '已移除', 'target' => 'gone', 'order' => 2]);

    expect(buildMenu(brumeUser()))->toBe([['title' => '訂單', 'icon' => 'receipt', 'url' => '/admin/orders']])
        ->and(buildMenu(brumeUserWith(['orders.view'])))->toHaveCount(1)
        ->and(buildMenu(brumeUserWith(['audit.view'])))->toBe([]);
});

it('translates titles and keeps groups free of urls', function () {
    $group = item(['type' => 'group', 'title' => 'brume::menu.system', 'icon' => 'settings', 'target' => '/ignored', 'order' => 1]);
    item(['type' => 'link', 'title' => 'brume::menu.dashboard', 'target' => '/', 'parent_id' => $group->id, 'order' => 1]);

    expect(buildMenu(brumeUser()))->toBe([
        ['title' => '系統管理', 'icon' => 'settings', 'children' => [['title' => '儀表板', 'url' => '/admin']]],
    ]);
});

it('orders by order, rows without an order last, then id', function () {
    item(['type' => 'link', 'title' => 'c', 'target' => 'https://e.com/c', 'order' => null]);
    item(['type' => 'link', 'title' => 'b', 'target' => 'https://e.com/b', 'order' => 2]);
    item(['type' => 'link', 'title' => 'a', 'target' => 'https://e.com/a', 'order' => 1]);
    item(['type' => 'link', 'title' => 'd', 'target' => 'https://e.com/d', 'order' => null]);

    expect(builtTitles(buildMenu(brumeUser())))->toBe(['a', 'b', 'c', 'd']);
});

it('survives orphans, cycles and children of pages', function () {
    $page = item(['type' => 'page', 'title' => '訂單', 'target' => 'orders', 'order' => 1]);
    item(['type' => 'link', 'title' => '頁面之下', 'target' => 'https://e.com/p', 'parent_id' => $page->id, 'order' => 1]);
    item(['type' => 'link', 'title' => '孤兒', 'target' => 'https://e.com/o', 'parent_id' => 9999, 'order' => 2]);
    $a = item(['type' => 'group', 'title' => '甲群', 'order' => 3]);
    $b = item(['type' => 'group', 'title' => '乙群', 'parent_id' => $a->id, 'order' => 1]);
    $a->update(['parent_id' => $b->id]);
    item(['type' => 'link', 'title' => '環內', 'target' => 'https://e.com/c', 'parent_id' => $a->id, 'order' => 1]);
    $self = item(['type' => 'group', 'title' => '自己', 'order' => 4]);
    $self->update(['parent_id' => $self->id]);
    $outer = item(['type' => 'group', 'title' => '外層', 'order' => 5]);
    $inner = item(['type' => 'group', 'title' => '內層', 'parent_id' => $outer->id, 'order' => 1]);
    item(['type' => 'link', 'title' => '葉', 'target' => 'https://e.com/l', 'parent_id' => $inner->id, 'order' => 1]);

    $admin = brumeUser();
    $titles = builtTitles(buildMenu($admin));

    expect($titles)->toContain('訂單', '頁面之下', '孤兒', '內層/葉')
        ->and($titles)->not->toContain('甲群', '乙群', '環內', '自己');
    foreach (buildMenu($admin) as $root) {
        foreach ($root['children'] ?? [] as $child) {
            expect($child)->not->toHaveKey('children');
        }
    }
});

it('queries the table once per request', function () {
    app(MenuImporter::class)->import($this->menuConfig);
    $builder = app(MenuBuilder::class);
    DB::enableQueryLog();

    $builder->itemsFor($admin = brumeUser());
    $builder->itemsFor(brumeUserWith(['orders.view']));
    $menuSelects = fn () => collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'brume_menu') && str_starts_with($q['query'], 'select'))->count();

    expect($menuSelects())->toBe(1);

    $builder->flush();
    $builder->itemsFor($admin);

    expect($menuSelects())->toBe(2);
});

it('shares the menu built from the table', function () {
    app(MenuImporter::class)->import($this->menuConfig);
    $this->actingAs(brumeUser(), 'brume');

    $props = $this->get('/admin')->assertOk()->viewData('page')['props']['brume'];

    expect(builtTitles($props['menu']))->toContain('儀表板', '訂單', '系統管理/選單');
});

it('derives breadcrumbs from the table', function () {
    app(MenuImporter::class)->import($this->menuConfig);
    MenuItem::query()->where('title', '訂單')->update(['title' => '訂單管理']);
    $this->actingAs(brumeUser(), 'brume');

    $props = $this->get('/admin/orders')->assertOk()->viewData('page')['props']['brume'];

    expect(array_column($props['breadcrumbs'], 'title'))->toBe(['儀表板', '訂單管理']);
});

it('falls back to the config menu when the table is missing', function () {
    Schema::drop('brume_menu');
    $user = brumeUserWith(['orders.view']);
    $this->actingAs($user, 'brume');

    $props = $this->get('/admin')->assertOk()->viewData('page')['props']['brume'];

    expect($props['menu'])->toBe(batchOneMenu($user))
        ->and(builtTitles($props['menu']))->toContain('訂單');
});

it('reports a missing table once per process', function () {
    Schema::drop('brume_menu');
    Exceptions::fake();
    $this->actingAs(brumeUser(), 'brume');

    $this->get('/admin')->assertOk();
    Exceptions::assertReportedCount(1);

    $this->get('/admin/orders')->assertOk();
    Exceptions::assertReportedCount(1);
});

it('falls back to the config menu, unreported, when the table is empty', function () {
    MenuItem::query()->delete();
    Exceptions::fake();
    $user = brumeUserWith(['orders.view']);
    $this->actingAs($user, 'brume');

    $props = $this->get('/admin')->assertOk()->viewData('page')['props']['brume'];

    expect($props['menu'])->toBe(batchOneMenu($user))
        ->and(builtTitles($props['menu']))->toContain('訂單');
    Exceptions::assertNothingReported();
});

it('shares no menu with a guest, whatever the table holds', function () {
    MenuItem::query()->delete();

    $props = $this->get('/admin/login')->assertOk()->viewData('page')['props']['brume'];

    expect($props['menu'])->toBe([]);
});
