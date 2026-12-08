<?php

use Brume\Facades\Brume;
use Brume\Menu\MenuPages;
use Brume\Models\MenuItem;
use Brume\Permissions\CatalogBuilder;
use Brume\Permissions\RouteMeta;
use Brume\Tests\Support\Controllers\OrderGridController;
use Brume\Tests\Support\Controllers\PermOrdersResource;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

function menuRoutes(Closure $routes): void
{
    Route::prefix('admin')->group($routes);
    Route::getRoutes()->refreshNameLookups();
}

/** The listed keys besides the package's own brume.* pages. */
function projectPageKeys(?MenuPages $pages = null): array
{
    return array_values(array_filter(array_keys(($pages ?? app(MenuPages::class))->all()), fn (string $key) => ! str_starts_with($key, 'brume.')));
}

it('lists resource, grid, page and keyed plain routes by key', function () {
    menuRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class);
        Route::brumeGrid('reports', OrderGridController::class);
        Route::brumePage('board', fn () => 'board');
        Route::get('stats', fn () => 'stats')->permissionKey('stats')->label('統計');
        Route::get('raw', fn () => 'raw');
    });

    $pages = app(MenuPages::class);

    expect(projectPageKeys())->toBe(['orders', 'reports', 'board', 'stats'])
        ->and($pages->url('orders'))->toBe('/admin/orders')
        ->and($pages->url('stats'))->toBe('/admin/stats')
        ->and($pages->all()['orders']['label'])->toBe('訂單')
        ->and($pages->all()['stats']['label'])->toBe('統計')
        ->and($pages->options()['stats'])->toBe('統計')
        ->and($pages->url('raw'))->toBeNull();
});

it('skips menu(false), parameter routes and shared keys after the first', function () {
    menuRoutes(function () {
        Route::brumeGrid('hidden', OrderGridController::class)->menu(false);
        Route::brumeGrid('shops/{shop}/reviews', OrderGridController::class);
        Route::get('first', fn () => 'one')->permissionKey('shared')->label('第一');
        Route::get('second', fn () => 'two')->permissionKey('shared')->label('第二');
        RouteMeta::set([Route::get('quiet', fn () => 'quiet')->permissionKey('quiet')], [CatalogBuilder::MENU => false]);
    });

    $pages = app(MenuPages::class);

    expect(projectPageKeys())->toBe(['shared'])
        ->and($pages->url('shared'))->toBe('/admin/first')
        ->and($pages->all()['shared']['label'])->toBe('第一');
});

it('maps urls back to keys', function () {
    menuRoutes(fn () => Route::brumeResource('orders', PermOrdersResource::class));
    $pages = app(MenuPages::class);

    expect($pages->keyForUrl('/admin/orders'))->toBe('orders')
        ->and($pages->keyForUrl('/admin/orders/'))->toBe('orders')
        ->and($pages->keyForUrl('/orders'))->toBe('orders')
        ->and($pages->keyForUrl('/orders?x=1'))->toBe('orders')
        ->and($pages->keyForUrl('/admin/orders/1/edit'))->toBeNull()
        ->and($pages->keyForUrl('/nowhere'))->toBeNull();
});

it('includes the package pages', function () {
    $pages = app(MenuPages::class);

    expect($pages->all())->toHaveKeys(['brume.users', 'brume.roles'])
        ->and($pages->url('brume.users'))->toBe(Brume::url('auth/users'))
        ->and($pages->all()['brume.users']['label'])->toBe('Admins');
});

it('survives route:cache serialization', function () {
    menuRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class);
        Route::brumeGrid('ledger', OrderGridController::class)->menu(false);
        Route::get('reports', [OrderGridController::class, 'index'])->permissionKey('reports')->label('報表');
    });
    $expected = app(MenuPages::class)->all();

    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->refreshActionLookups();
    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    $compiled = unserialize(serialize($routes->compile()));
    $cached = (new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']))
        ->setRouter(app('router'))->setContainer(app());

    $catalog = CatalogBuilder::build($cached->getRoutes());
    expect((new MenuPages($cached->getRoutes(), $catalog))->all())->toBe($expected)
        ->and($expected)->toHaveKeys(['orders', 'reports'])->not->toHaveKey('ledger');
});

it('stores menu rows with typed casts and ordered children, nulls last', function () {
    expect(Schema::hasTable('brume_menu'))->toBeTrue();

    $group = MenuItem::create(['type' => 'group', 'title' => 'G']);
    MenuItem::create(['type' => 'link', 'title' => 'none', 'target' => '/x', 'parent_id' => $group->id]);
    MenuItem::create(['type' => 'link', 'title' => 'two', 'target' => '/x', 'parent_id' => $group->id, 'order' => 2]);
    MenuItem::create(['type' => 'link', 'title' => 'one', 'target' => '/x', 'parent_id' => $group->id, 'order' => 1, 'enabled' => false]);

    $children = $group->fresh()->children;

    expect($children->pluck('title')->all())->toBe(['one', 'two', 'none'])
        ->and($children[0]->enabled)->toBeFalse()
        ->and($children[0]->order)->toBe(1)
        ->and($children[0]->parent_id)->toBe($group->id)
        ->and($children[0]->parent->title)->toBe('G')
        ->and($group->fresh()->enabled)->toBeTrue();
});
