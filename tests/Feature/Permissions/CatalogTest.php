<?php

use Brume\Facades\Brume;
use Brume\Permissions\Catalog;
use Brume\Permissions\CatalogBuilder;
use Brume\Tests\Support\Controllers\OrderGridController;
use Brume\Tests\Support\Controllers\PermOrdersResource;
use Brume\Tests\Support\Controllers\PermPlainResource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Support\Facades\Route;

function catalogRoutes(Closure $routes): void
{
    Route::prefix('admin')->group($routes);
    Route::getRoutes()->refreshNameLookups();
}

function catalogResource(string $key): ?array
{
    return Brume::permissions()->resource($key);
}

/** The catalog's resource keys besides the package's own brume.users, brume.roles and brume.menu. */
function projectResourceKeys(): array
{
    return array_values(array_filter(array_column(Brume::permissions()->toArray()['resources'], 'key'), fn (string $key) => ! str_starts_with($key, 'brume.')));
}

function abilityKeys(string $key): array
{
    return array_column(catalogResource($key)['abilities'], 'key');
}

it('gives a resource the five built-in abilities in order, labelled by its name', function () {
    catalogRoutes(fn () => Route::brumeResource('orders', PermOrdersResource::class));

    $resource = catalogResource('orders');
    expect($resource['label'])->toBe('訂單')
        ->and(array_slice(abilityKeys('orders'), 0, 5))->toBe(['view', 'create', 'update', 'delete', 'export'])
        ->and(projectResourceKeys())->toBe(['orders']);
});

it('derives dotted keys from nested uris and drops parameters', function () {
    catalogRoutes(function () {
        Route::brumeResource('shop/products', PermPlainResource::class);
        Route::brumeGrid('shops/{shop}/reviews', OrderGridController::class);
    });

    expect(catalogResource('shop.products'))->not->toBeNull()
        ->and(catalogResource('shop.products')['label'])->toBe('shop.products')
        ->and(catalogResource('shops.reviews'))->not->toBeNull();
});

it('keeps the uri key when the route is named brume.*', function () {
    catalogRoutes(fn () => Route::brumeResource('orders', PermPlainResource::class)->names('brume.orders'));

    expect(catalogResource('orders'))->not->toBeNull()
        ->and(catalogResource('brume.orders'))->toBeNull();
});

it('gives brumeGrid and brumePage only view unless abilities are listed', function () {
    catalogRoutes(function () {
        Route::brumeGrid('reports', OrderGridController::class);
        Route::brumePage('dash', OrderGridController::class);
        Route::brumeGrid('ledger', OrderGridController::class)->abilities(['export', 'create']);
    });

    expect(abilityKeys('reports'))->toBe(['view'])
        ->and(abilityKeys('dash'))->toBe(['view'])
        ->and(abilityKeys('ledger'))->toBe(['view', 'create', 'export']);
});

it('appends custom abilities from attributes and permissions() after the built-ins', function () {
    catalogRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class)->permissions(['archive' => '封存']);
    });

    expect(catalogResource('orders')['abilities'])->toBe([
        ['key' => 'view'], ['key' => 'create'], ['key' => 'update'], ['key' => 'delete'], ['key' => 'export'],
        ['key' => 'refund', 'label' => '退款'], ['key' => 'ship', 'label' => '出貨'], ['key' => 'archive', 'label' => '封存'],
    ]);
    expect(Brume::permissions()->has('orders.refund'))->toBeTrue();
});

it('takes the label from label(), else the Resource name, else the key', function () {
    catalogRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class)->label('客戶訂單');
        Route::brumeResource('plain', PermPlainResource::class);
        Route::brumeGrid('stats', OrderGridController::class);
    });

    expect(catalogResource('orders')['label'])->toBe('客戶訂單')
        ->and(catalogResource('plain')['label'])->toBe('plain')
        ->and(catalogResource('stats')['label'])->toBe('stats');
});

it('merges routes sharing an explicit permissionKey into one resource', function () {
    catalogRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class);
        Route::brumeResource('stock-imports', PermPlainResource::class)->permissionKey('orders');
    });

    expect(projectResourceKeys())->toBe(['orders'])
        ->and(catalogResource('stock-imports'))->toBeNull()
        ->and(catalogResource('orders')['label'])->toBe('訂單');
});

it('refuses two routes that derive the same key', function () {
    catalogRoutes(function () {
        Route::brumeGrid('orders', OrderGridController::class);
        Route::prefix('x')->group(fn () => Route::brumeGrid('orders', OrderGridController::class)->permissionKey('orders-x'));
        Route::brumeGrid('Orders', OrderGridController::class);
    });

    $message = thrownMessage(fn () => Brume::permissions(), LogicException::class);
    expect($message)->toContain('admin/orders')->toContain('admin/Orders')->toContain('orders');
});

it('refuses the reserved brume. prefix from a project route', function () {
    catalogRoutes(fn () => Route::brumeGrid('mine', OrderGridController::class)->permissionKey('brume.mine'));

    expect(thrownMessage(fn () => Brume::permissions(), LogicException::class))
        ->toContain('admin/mine')->toContain('brume.mine')->toContain('保留');
});

it('refuses a derived key under brume.', function () {
    catalogRoutes(fn () => Route::brumeGrid('brume/mine', OrderGridController::class));

    expect(thrownMessage(fn () => Brume::permissions(), LogicException::class))->toContain('brume.mine');
});

it('refuses malformed keys and permission names', function () {
    catalogRoutes(fn () => Route::brumeGrid('a', OrderGridController::class)->permissionKey('Bad Key'));
    expect(thrownMessage(fn () => Brume::permissions(), LogicException::class))->toContain('admin/a')->toContain('Bad Key');
});

it('refuses a malformed plain-route permission name', function () {
    catalogRoutes(fn () => Route::get('reports', [OrderGridController::class, 'index'])->brumePermission('reports'));

    expect(thrownMessage(fn () => Brume::permissions(), LogicException::class))->toContain('admin/reports')->toContain('reports');
});

it('makes a plain route with permissionKey and label a resource with view', function () {
    catalogRoutes(fn () => Route::get('reports', [OrderGridController::class, 'index'])->permissionKey('reports')->label('報表'));

    expect(catalogResource('reports'))->toBe(['key' => 'reports', 'label' => '報表', 'abilities' => [['key' => 'view']]]);
});

it('declares a built-in ability from brumePermission() on a plain route', function () {
    catalogRoutes(function () {
        Route::get('export', [OrderGridController::class, 'index'])->brumePermission('tools.export');
        Route::get('odd', [OrderGridController::class, 'index'])->brumePermission('tools.frobnicate');
    });

    expect(Brume::permissions()->has('tools.export'))->toBeTrue()
        ->and(Brume::permissions()->has('tools.frobnicate'))->toBeFalse();
});

it('gives a resource created by brumePermission() view as well, since every ability implies view', function () {
    catalogRoutes(fn () => Route::get('nightly', [OrderGridController::class, 'index'])->brumePermission('nightly.update'));

    expect(abilityKeys('nightly'))->toBe(['view', 'update']);
});

it('answers has(), resource() and keyForRoute()', function () {
    catalogRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class);
        Route::get('loose', [OrderGridController::class, 'index']);
    });
    $catalog = Brume::permissions();
    $routes = collect(Route::getRoutes()->getRoutes());

    expect($catalog->has('orders.view'))->toBeTrue()
        ->and($catalog->has('orders.nope'))->toBeFalse()
        ->and($catalog->has('nothing.view'))->toBeFalse()
        ->and($catalog->has('view'))->toBeFalse()
        ->and($catalog->resource('nothing'))->toBeNull()
        ->and($catalog->keyForRoute($routes->first(fn ($r) => $r->uri() === 'admin/orders/{_brume_record}/edit')))->toBe('orders')
        ->and($catalog->keyForRoute($routes->first(fn ($r) => $r->uri() === 'admin/orders/_brume/export')))->toBe('orders')
        ->and($catalog->keyForRoute($routes->first(fn ($r) => $r->uri() === 'admin/loose')))->toBeNull();
});

it('stores menu(false) as plain metadata', function () {
    catalogRoutes(fn () => Route::brumeGrid('orders', OrderGridController::class)->menu(false));

    $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'admin/orders');
    expect($route->getAction('brume_menu'))->toBeFalse();
});

it('survives route:cache serialisation and keeps closure-free metadata', function () {
    catalogRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class)->permissions(['archive' => '封存'])->label('訂單');
        Route::brumeGrid('ledger', OrderGridController::class)->abilities(['export'])->menu(false);
        Route::get('reports', [OrderGridController::class, 'index'])->permissionKey('reports')->label('報表');
        Route::get('tools', [OrderGridController::class, 'index'])->brumePermission('tools.export');
    });
    $expected = Brume::permissions()->toArray();

    // The steps of RouteCacheCommand: refresh the lookups, wrap closure actions for serialisation, compile.
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->refreshActionLookups();
    $closures = [];
    foreach ($routes as $route) {
        foreach ($route->getAction() as $key => $value) {
            if ($value instanceof Closure && $key !== 'uses') {
                $closures[] = $route->uri().' ['.$key.']';
            }
        }
        $route->prepareForSerialization();
    }
    // No Brume metadata (brume_* keys) may hold a closure; only a route's own `uses` closure is wrapped.
    expect($closures)->toBe([]);

    $compiled = $routes->compile();
    $compiled = unserialize(serialize($compiled));
    $cached = (new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']))
        ->setRouter(app('router'))->setContainer(app());

    expect(CatalogBuilder::build($cached->getRoutes())->toArray())->toBe($expected)
        ->and(CatalogBuilder::build($cached->getRoutes())->has('tools.export'))->toBeTrue();

    // The built-in pages' labels are translation keys kept as strings, read in the current locale.
    app()->setLocale('en');
    expect(CatalogBuilder::build($cached->getRoutes())->resource('brume.users')['label'])->toBe('Admins');
    app()->setLocale('zh_TW');
    expect(CatalogBuilder::build($cached->getRoutes())->resource('brume.users')['label'])->toBe('管理員');
});

it('builds a catalog that satisfies the PermissionCatalog schema and its semantic rules', function () {
    catalogRoutes(function () {
        Route::brumeResource('orders', PermOrdersResource::class);
        Route::brumeResource('shop/products', PermPlainResource::class);
        Route::brumeGrid('ledger', OrderGridController::class)->abilities(['export']);
        Route::get('reports', [OrderGridController::class, 'index'])->permissionKey('reports')->label('報表');
    });
    $catalog = Brume::permissions()->toArray();

    expect(JsonSchema::errors($catalog, 'PermissionCatalog'))->toBe([]);

    $keys = array_column($catalog['resources'], 'key');
    expect($keys)->toBe(array_values(array_unique($keys)));
    foreach ($catalog['resources'] as $resource) {
        $abilities = array_column($resource['abilities'], 'key');
        expect($abilities)->toBe(array_values(array_unique($abilities)));
        foreach ($resource['abilities'] as $ability) {
            if (! in_array($ability['key'], ['view', 'create', 'update', 'delete', 'export'], true)) {
                expect($ability['label'] ?? '')->not->toBe('');
            }
        }
    }
});

it('has only the package\'s own 管理員, 角色, 選單, 操作紀錄 and 設定 with no project routes marked', function () {
    app()->setLocale('zh_TW');
    expect(array_column(Brume::permissions()->toArray()['resources'], 'label', 'key'))->toBe(['brume.users' => '管理員', 'brume.roles' => '角色', 'brume.menu' => '選單', 'brume.logs' => '操作紀錄', 'brume.settings' => '設定']);
});

it('answers has() from a precomputed name set, without translating labels per check', function () {
    $catalog = new Catalog([
        ['key' => 'brume.users', 'label' => 'brume::menu.users', 'abilities' => [['key' => 'view'], ['key' => 'update']]],
        ['key' => 'reports.sales', 'label' => '銷售', 'abilities' => [['key' => 'view'], ['key' => 'refund', 'label' => '退款']]],
    ]);
    $translator = app('translator');
    app()->instance('translator', Mockery::mock(Translator::class)->shouldNotReceive('get')->getMock());

    try {
        expect($catalog->has('brume.users.update'))->toBeTrue()
            ->and($catalog->has('reports.sales.refund'))->toBeTrue()
            ->and($catalog->has('reports.sales.delete'))->toBeFalse()
            ->and($catalog->has('reports.view'))->toBeFalse()
            ->and($catalog->has('brume.users'))->toBeFalse()
            ->and($catalog->has('nodot'))->toBeFalse();
    } finally {
        app()->instance('translator', $translator);
    }

    // Labels still follow the current locale when read.
    app()->setLocale('en');
    $en = $catalog->resource('brume.users')['label'];
    app()->setLocale('zh_TW');
    expect($catalog->resource('brume.users')['label'])->toBe('管理員')->not->toBe($en);
});
