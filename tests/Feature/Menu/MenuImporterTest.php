<?php

use Brume\Menu\MenuImporter;
use Brume\Menu\MenuPages;
use Brume\Models\MenuItem;
use Brume\Tests\Support\Controllers\PermOrdersResource;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

function importMenu(array $config): array
{
    return app(MenuImporter::class)->import($config);
}

it('imports on migrate', function () {
    expect(MenuItem::query()->count())->toBeGreaterThan(0)
        ->and(MenuItem::query()->where('type', 'page')->pluck('target')->all())->toContain('brume.users', 'brume.roles');
});

it('imports the workbench config', function () {
    $config = require __DIR__.'/../../../workbench/config/brume.php';
    menuRoutes(fn () => Route::brumeResource('orders', PermOrdersResource::class));

    $warnings = importMenu($config['menu']);

    $orders = MenuItem::query()->where('title', 'workbench::menu.orders')->first();
    $dashboard = MenuItem::query()->where('title', 'brume::menu.dashboard')->first();
    $groups = MenuItem::query()->where('type', 'group')->get();

    expect($warnings)->toBe([])
        ->and($orders->type)->toBe('page')->and($orders->target)->toBe('orders')->and($orders->parent_id)->toBeNull()
        ->and($dashboard->type)->toBe('link')->and($dashboard->target)->toBe('/')->and($dashboard->permission)->toBeNull()
        ->and($groups)->toHaveCount(count(array_filter($config['menu'], fn ($item) => isset($item['children']))))
        ->and(MenuItem::query()->whereNull('parent_id')->orderBy('order')->pluck('order')->all())->toBe(range(1, count($config['menu'])))
        ->and(MenuItem::query()->where('type', 'group')->get()->every(fn ($g) => $g->children->pluck('order')->all() === range(1, $g->children->count())))->toBeTrue()
        ->and(MenuItem::query()->where('title', 'brume::menu.menu')->exists())->toBeTrue();
});

it('copies brumePermission onto a link to a plain route', function () {
    menuRoutes(function () {
        Route::get('stats', fn () => 'stats')->brumePermission('stats.view');
        Route::get('raw', fn () => 'raw');
    });

    importMenu([
        ['title' => 'P', 'url' => '/admin/stats'],
        ['title' => 'S', 'url' => '/stats'],
        ['title' => 'R', 'url' => '/raw'],
        ['title' => 'E', 'url' => 'https://example.com/x'],
    ]);

    expect(MenuItem::query()->where('title', 'P')->first())->type->toBe('link')->permission->toBe('stats.view')
        ->and(MenuItem::query()->where('title', 'S')->first())->type->toBe('link')->permission->toBe('stats.view')
        ->and(MenuItem::query()->where('title', 'R')->first()->permission)->toBeNull()
        ->and(MenuItem::query()->where('title', 'E')->first())->target->toBe('https://example.com/x')->permission->toBeNull();
});

it('keeps a url with a query string, a fragment or a host as a link', function () {
    menuRoutes(fn () => Route::brumeResource('orders', PermOrdersResource::class));

    importMenu([
        ['title' => 'Q', 'url' => '/orders?status=pending'],
        ['title' => 'F', 'url' => '/orders#top'],
        ['title' => 'H', 'url' => 'https://other.host/admin/orders'],
        ['title' => 'P', 'url' => '/orders'],
        ['title' => 'N', 'url' => 'orders'],
        ['title' => 'NQ', 'url' => 'orders?x=1'],
    ]);

    $rows = MenuItem::query()->get()->keyBy('title');

    expect($rows['Q'])->type->toBe('link')->target->toBe('/orders?status=pending')
        ->and($rows['F'])->type->toBe('link')->target->toBe('/orders#top')
        ->and($rows['H'])->type->toBe('link')->target->toBe('https://other.host/admin/orders')->permission->toBeNull()
        ->and($rows['P'])->type->toBe('page')->target->toBe('orders')
        ->and($rows['N'])->type->toBe('page')->target->toBe('orders')
        ->and($rows['NQ'])->type->toBe('link')->target->toBe('/orders?x=1');
});

it('skips an item or child that is not an array with a warning', function () {
    $warnings = importMenu([
        'oops',
        ['title' => 'G', 'children' => [42, ['title' => 'ok', 'url' => 'https://example.com/ok']]],
        ['title' => 'fine', 'url' => 'https://example.com/fine'],
    ]);

    expect($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain('string')->and($warnings[1])->toContain('int')
        ->and(MenuItem::query()->where('title', 'G')->first()->children->pluck('title')->all())->toBe(['ok'])
        ->and(MenuItem::query()->where('title', 'fine')->exists())->toBeTrue();
});

it('appends missing package pages under 系統管理', function () {
    importMenu([['title' => 'D', 'icon' => 'x', 'url' => '/']]);

    $group = MenuItem::query()->where('type', 'group')->sole();

    expect($group->title)->toBe('brume::menu.system')->and($group->icon)->toBe('settings')->and($group->order)->toBe(2)
        ->and($group->children->pluck('target')->all())->toBe(['brume.users', 'brume.roles', 'brume.menu', 'brume.logs', 'brume.settings'])
        ->and($group->children->pluck('type')->unique()->all())->toBe(['page'])
        ->and($group->children->pluck('order')->all())->toBe([1, 2, 3, 4, 5]);
});

it('stores package page titles as translation keys, not the import-time locale', function () {
    app()->setLocale('en');
    importMenu([['title' => 'D', 'url' => '/']]);

    $titles = MenuItem::query()->where('type', 'page')->pluck('title', 'target');

    expect($titles['brume.users'])->toBe('brume::menu.users')->and($titles['brume.roles'])->toBe('brume::menu.roles');
    app()->setLocale('zh_TW');
    expect(__($titles['brume.users']))->toBe('管理員');
});

it('appends only the missing package pages to an existing 系統管理 group', function () {
    importMenu([['title' => 'brume::menu.system', 'children' => [['title' => 'U', 'url' => '/auth/users']]]]);

    $group = MenuItem::query()->where('type', 'group')->sole();

    expect($group->children->pluck('target')->all())->toBe(['brume.users', 'brume.roles', 'brume.menu', 'brume.logs', 'brume.settings'])
        ->and($group->children->pluck('title')->first())->toBe('U')
        ->and(MenuItem::query()->where('type', 'group')->count())->toBe(1);
});

it('skips third-level items and drops a group url with warnings', function () {
    $warnings = importMenu([
        ['title' => 'G', 'url' => '/auth/users', 'children' => [
            ['title' => 'deep', 'children' => [['title' => 'deeper', 'url' => '/x']]],
            ['title' => 'ok', 'url' => '/ok'],
        ]],
    ]);

    $group = MenuItem::query()->where('title', 'G')->first();

    expect($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain('G')->and($warnings[1])->toContain('deep')
        ->and($group->target)->toBeNull()
        ->and($group->children->pluck('title')->all())->toBe(['ok'])
        ->and(MenuItem::query()->whereIn('title', ['deep', 'deeper'])->exists())->toBeFalse();
});

it('refuses a non-empty table without --force', function () {
    MenuItem::query()->delete();
    MenuItem::create(['type' => 'link', 'title' => 'keep', 'target' => '/k']);

    $this->artisan('brume:menu-import')->expectsOutputToContain('--force')->assertExitCode(1);

    expect(MenuItem::query()->pluck('title')->all())->toBe(['keep']);
});

it('imports into an empty table and reimports with --force', function () {
    MenuItem::query()->delete();
    config(['brume.menu' => [['title' => 'only', 'url' => '/only']]]);

    $this->artisan('brume:menu-import')->assertExitCode(0);
    expect(MenuItem::query()->where('title', 'only')->exists())->toBeTrue();

    MenuItem::create(['type' => 'link', 'title' => 'extra', 'target' => '/e']);
    $this->artisan('brume:menu-import', ['--force' => true])->assertExitCode(0);

    expect(MenuItem::query()->where('title', 'extra')->exists())->toBeFalse()
        ->and(MenuItem::query()->where('title', 'only')->exists())->toBeTrue();
});

it('resolves MenuPages once per scope', function () {
    expect(app(MenuPages::class))->toBe(app(MenuPages::class));
    $first = app(MenuPages::class);
    app()->forgetScopedInstances();

    expect(app(MenuPages::class))->not->toBe($first);
});

/** The upgrade migration of batch 3 (spec §7): appends 操作紀錄 to a menu table that already has rows. */
function runLogsMenuMigration(): void
{
    (require __DIR__.'/../../../database/migrations/2026_12_09_000002_append_operation_log_menu_item.php')->up();
}

it('appends 操作紀錄 to an existing menu on migrate', function () {
    // A batch-2 install: the config menu imported before the logs page existed, then edited (系統管理 holds a link too).
    importMenu((require __DIR__.'/../../../workbench/config/brume.php')['menu']);
    MenuItem::query()->where('target', 'brume.logs')->delete();
    $system = MenuItem::query()->where('type', 'group')->where('title', 'brume::menu.system')->sole();
    MenuItem::create(['type' => 'link', 'title' => 'docs', 'target' => 'https://example.com', 'parent_id' => $system->id, 'order' => 9]);
    $before = MenuItem::query()->count();

    runLogsMenuMigration();

    $logs = MenuItem::query()->where('target', 'brume.logs')->sole();
    expect($logs->type)->toBe('page')
        ->and($logs->title)->toBe('brume::menu.logs')
        ->and($logs->parent_id)->toBe($system->id)
        ->and($logs->order)->toBe(10)
        ->and(MenuItem::query()->count())->toBe($before + 1);

    runLogsMenuMigration();
    $this->artisan('brume:menu-import', ['--force' => true])->assertExitCode(0);

    expect(MenuItem::query()->where('target', 'brume.logs')->count())->toBe(1);
});

it('appends 操作紀錄 once and counts what it appended', function () {
    importMenu([['title' => 'D', 'url' => 'https://example.com']]);
    MenuItem::query()->where('target', 'brume.logs')->delete();
    $importer = app(MenuImporter::class);

    expect($importer->appendMissingPackagePages())->toBe(1)
        ->and($importer->appendMissingPackagePages())->toBe(0)
        ->and(MenuItem::query()->where('type', 'group')->sole()->children->pluck('target')->all())
        ->toBe(['brume.users', 'brume.roles', 'brume.menu', 'brume.settings', 'brume.logs']);
});

it('creates 系統管理 at the end when the menu has none', function () {
    importMenu([['title' => 'D', 'url' => 'https://example.com']]);
    MenuItem::query()->where('type', 'group')->get()->each(function (MenuItem $group) {
        MenuItem::query()->where('parent_id', $group->id)->delete();
        $group->delete();
    });

    expect(app(MenuImporter::class)->appendMissingPackagePages())->toBe(5);

    $group = MenuItem::query()->where('type', 'group')->sole();
    expect($group->title)->toBe('brume::menu.system')->and($group->order)->toBe(2)
        ->and($group->children->pluck('order')->all())->toBe([1, 2, 3, 4, 5]);
});

it('does nothing on an empty menu table', function () {
    MenuItem::query()->delete();

    runLogsMenuMigration();

    expect(MenuItem::query()->count())->toBe(0);
});

it('reports a failed append without failing the migration', function () {
    importMenu([['title' => 'D', 'url' => 'https://example.com']]);
    app()->bind(MenuImporter::class, fn () => throw new RuntimeException('boom'));
    Exceptions::fake();

    runLogsMenuMigration();

    Exceptions::assertReported(RuntimeException::class);
});
