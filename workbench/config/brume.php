<?php

use Workbench\App\Http\Controllers\DashboardController;

use function Orchestra\Testbench\workbench_path;

// Overrides for the package's config/brume.php, applied by WorkbenchServiceProvider when the
// workbench runs as a dev server (testbench serve). Pest keeps the package defaults.
return [
    // A dotted override preserves the package's MIME allowlist and temporary upload defaults.
    'uploads.disk' => 'brume_demo',

    'home' => DashboardController::class,

    // testbench's base_path() is its own skeleton, so point Brume at the workbench routes.
    'routes' => [
        'host' => workbench_path('routes', 'brume.php'),
    ],

    // Runs like a project installed with `brume:install --frontend`: workbench/resources/js/brume is
    // built by `composer build` (pnpm --dir frontend build:workbench) into public/build-brume.
    // WORKBENCH_FRONTEND=precompiled serves the committed dist/ instead (published to
    // public/vendor/brume); e2e/serve-precompiled.sh uses it for the precompiled browser check.
    'frontend' => [
        'mode' => getenv('WORKBENCH_FRONTEND') === 'precompiled' ? 'precompiled' : 'vite',
    ],

    'menu' => [
        ['title' => 'brume::menu.dashboard', 'icon' => 'layout-dashboard', 'url' => '/'],
        ['title' => 'workbench::menu.orders', 'icon' => 'receipt', 'url' => '/orders'],
        ['title' => 'workbench::menu.grid_showcase', 'icon' => 'table-properties', 'url' => '/grid-showcase'],
        ['title' => 'workbench::menu.compositions', 'icon' => 'layers', 'url' => '/compositions'],
        ['title' => 'workbench::menu.components', 'icon' => 'blocks', 'url' => '/components'],
        ['title' => 'workbench::menu.metrics', 'icon' => 'gauge', 'url' => '/metrics'],
        ['title' => 'workbench::menu.catalog', 'icon' => 'package', 'children' => [
            ['title' => 'workbench::menu.products', 'icon' => 'shopping-bag', 'url' => '/products'],
            ['title' => 'workbench::menu.product_categories', 'icon' => 'folder-tree', 'url' => '/product-categories'],
        ]],
        ['title' => 'workbench::menu.ordering', 'icon' => 'arrow-down-up', 'children' => [
            ['title' => 'workbench::menu.nav_menus', 'icon' => 'menu', 'url' => '/nav-menus'],
            ['title' => 'workbench::menu.home_banners', 'icon' => 'image', 'url' => '/home-banners'],
            ['title' => 'workbench::menu.product_category_tree', 'icon' => 'list-tree', 'url' => '/product-category-tree'],
        ]],
        ['title' => 'workbench::menu.custom_pages', 'icon' => 'layout-grid', 'children' => [
            ['title' => 'workbench::menu.widgets', 'icon' => 'blocks', 'url' => '/widgets'],
            ['title' => 'workbench::menu.category_board', 'icon' => 'folder-tree', 'url' => '/category-board'],
            ['title' => 'workbench::menu.order_summary', 'icon' => 'file-text', 'url' => '/order-summary'],
        ]],
        ['title' => 'workbench::menu.promotions', 'icon' => 'gift', 'url' => '/promotions'],
        ['title' => 'workbench::menu.partner_applications', 'icon' => 'clipboard-list', 'url' => '/partner-applications'],
        // The built-in pages (管理員, 角色); a menu item the user may not open is left out, and so is an empty group.
        ['title' => 'brume::menu.system', 'icon' => 'settings', 'children' => [
            ['title' => 'brume::menu.users', 'icon' => 'users', 'url' => '/auth/users'],
            ['title' => 'brume::menu.roles', 'icon' => 'shield', 'url' => '/auth/roles'],
            ['title' => 'brume::menu.menu', 'icon' => 'list-tree', 'url' => '/auth/menu'],
            ['title' => 'brume::menu.logs', 'icon' => 'history', 'url' => '/auth/logs'],
            ['title' => 'brume::menu.settings', 'icon' => 'sliders-horizontal', 'url' => '/auth/settings'],
        ]],
    ],
];
