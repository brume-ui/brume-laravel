<?php

// Workbench admin routes. workbench/config/brume.php points brume.routes.host here, so Brume
// loads this file inside its route group, behind brume.auth and brume.authorize.

use Brume\Dashboard\Dashboard;
use Brume\Facades\Brume;
use Brume\Form\Fields\Tree;
use Brume\Html\HtmlSanitizer;
use Brume\Menu\MenuBuilder;
use Brume\Menu\MenuImporter;
use Brume\Models\Setting;
use Brume\Resource\ResourceRouteRegistrar;
use Brume\Settings\SettingsStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Workbench\App\Http\Controllers\CaptchaDemoController;
use Workbench\App\Http\Controllers\CategoryBoardController;
use Workbench\App\Http\Controllers\CategoryEntryController;
use Workbench\App\Http\Controllers\CompositionController;
use Workbench\App\Http\Controllers\GridShowcaseController;
use Workbench\App\Http\Controllers\HomeBannerController;
use Workbench\App\Http\Controllers\MetricsShowcaseController;
use Workbench\App\Http\Controllers\NavMenuController;
use Workbench\App\Http\Controllers\OrderController;
use Workbench\App\Http\Controllers\OrderSummaryController;
use Workbench\App\Http\Controllers\PartnerApplicationController;
use Workbench\App\Http\Controllers\ProductCategoryController;
use Workbench\App\Http\Controllers\ProductCategoryTreeController;
use Workbench\App\Http\Controllers\ProductController;
use Workbench\App\Http\Controllers\PromotionController;
use Workbench\App\Http\Controllers\ShowcaseStockController;
use Workbench\App\Http\Controllers\StockImportController;
use Workbench\App\Http\Controllers\WidgetGalleryController;
use Workbench\App\Models\CatalogProduct;
use Workbench\App\Models\Order;
use Workbench\App\Models\PartnerApplication;
use Workbench\App\Models\ShowcaseItem;
use Workbench\App\Support\E2e;
use Workbench\Database\Seeders\CatalogSeeder;
use Workbench\Database\Seeders\DatabaseSeeder;
use Workbench\Database\Seeders\ListToolsSeeder;
use Workbench\Database\Seeders\PartnerApplicationSeeder;
use Workbench\Database\Seeders\PermissionSeeder;

Route::brumeResource('compositions', CompositionController::class)->names('brume.compositions');
Route::brumeResource('orders', OrderController::class)->names('brume.orders');
Route::brumeResource('grid-showcase', GridShowcaseController::class)->names('brume.grid-showcase');
Route::brumeResource('products', ProductController::class)->names('brume.products');
Route::brumeResource('product-categories', ProductCategoryController::class)->names('brume.product-categories');
Route::brumeResource('captcha-demos', CaptchaDemoController::class)->names('brume.captcha-demos')->menu(false);
Route::brumeResource('promotions', PromotionController::class)->names('brume.promotions');
Route::brumeResource('nav-menus', NavMenuController::class)->names('brume.nav-menus');
Route::brumeResource('home-banners', HomeBannerController::class)->names('brume.home-banners');
Route::brumeResource('product-category-tree', ProductCategoryTreeController::class)->names('brume.product-category-tree');
// 合作申請: a step form (Form::steps()) with a conditional step and drafts.
Route::brumeResource('partner-applications', PartnerApplicationController::class)->names('brume.partner-applications');

// 自訂頁面: Page layouts with widgets. Fragment routes are ordinary routes inside the Brume group
// (so they are behind brume.auth) and answer 404 unless the request carries X-Brume-Fragment: 1.
// Plain routes are super-only unless marked: ->permissionKey() puts them (and the fragments the page loads) in one
// permission group, so a role granted `widgets.view` sees the page and its fragments.
Route::get('widgets', WidgetGalleryController::class)->name('brume.widgets')->permissionKey('widgets')->label('Widgets 總覽');
// The embedded form submits to this resource (store, remote options, upload); it is not in the menu.
Route::brumeResource('category-entries', CategoryEntryController::class)->names('brume.category-entries')->menu(false);
Route::brumePage('category-board', CategoryBoardController::class)->name('brume.category-board');
Route::brumePage('order-summary', OrderSummaryController::class)->name('brume.order-summary');
Route::get('fragments/gallery-details', [WidgetGalleryController::class, 'details'])->name('brume.fragments.gallery-details')->permissionKey('widgets');
Route::get('fragments/order-history', [WidgetGalleryController::class, 'history'])->name('brume.fragments.order-history')->permissionKey('widgets');
Route::get('fragments/order-notes', [OrderSummaryController::class, 'notes'])->name('brume.fragments.order-notes')->permissionKey('order-summary');
// 列表工具 (Grid 示範 toolbar and row tools, 商品分類 row tools): two small resources the dialogs open, not in the menu
// (showcase-stock is also kept out of the menu editor's 頁面 list; stock-imports stays listed, because a plain route has no
// ->menu(false) and its fragment below would then take its place),
// and the fragments the lazy dialogs fetch.
Route::brumeResource('stock-imports', StockImportController::class)->names('brume.stock-imports');
Route::brumeResource('showcase-stock', ShowcaseStockController::class)->names('brume.showcase-stock')->menu(false);
Route::get('fragments/stock-imports', [StockImportController::class, 'log'])->name('brume.fragments.stock-imports')->permissionKey('stock-imports');
Route::get('fragments/category-products/{category}', [ProductCategoryController::class, 'products'])->name('brume.fragments.category-products')->permissionKey('product-categories');
// Workbench only: lazy content that fails on purpose (500, 404, a body that is not a fragment).
Route::get('fragments/fail/{kind}', [WidgetGalleryController::class, 'fail'])->whereIn('kind', ['server', 'missing', 'invalid'])->name('brume.fragments.fail');

// 元件展示: one registered component (ComponentShowcase.tsx) that renders the whole brume-react kit.
Route::get('components', fn () => Dashboard::make('元件展示')
    ->component('ComponentShowcase', ['dashboardUrl' => route('brume.home')]))
    ->name('brume.components')->permissionKey('components')->label('元件展示');

// 指標卡: every kind of metric card, six with a range switch, a card that fails on purpose and the orders Grid below.
Route::brumePage('metrics', MetricsShowcaseController::class)->name('brume.metrics');

// Workbench only: flashes the same toast every time, for the "identical flash twice" check.
Route::get('_demo/toast', function () {
    Brume::toast('success', '已儲存');

    return redirect()->back(fallback: route('brume.home'));
})->name('brume.demo.toast');

// Workbench only (e2e, not in the menu): a component name nobody registered, to check the
// guidance shown instead of an empty slot.
Route::get('_demo/missing-component', fn () => Dashboard::make('缺少元件')->component('not-registered'))
    ->name('brume.demo.missing-component');

// Workbench only: the color swatches Grid 示範 shows as images and offers as downloads (no
// network needed). ?download=1 sends it as an attachment.
Route::get('_demo/swatch/{color}.svg', function (Request $request, string $color) {
    abort_unless(isset(ShowcaseItem::COLORS[$color]), 404);

    [$label, $hex] = ShowcaseItem::COLORS[$color];
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
        .'<title>'.e($label).'</title><rect width="64" height="64" rx="12" fill="'.$hex.'"/></svg>';

    return response($svg, 200, ['Content-Type' => 'image/svg+xml']
        + ($request->boolean('download') ? ['Content-Disposition' => 'attachment; filename="swatch-'.$color.'.svg"'] : []));
})->where('color', '[a-z]+')->name('brume.demo.swatch');

// Workbench only (e2e: BRUME_FAKE_GEOCODER=1 points the map tiles here): one fixed 1x1 PNG for every tile, so
// no test fetches OpenStreetMap tiles.
Route::get('_demo/tile/{z}/{x}/{y}.png', fn () => response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='), 200, [
    'Content-Type' => 'image/png',
    'Cache-Control' => 'public, max-age=31536000, immutable',
]))->whereNumber(['z', 'x', 'y'])->name('brume.demo.tile');

// Workbench only (e2e, not in the menu): puts back the 41 `LT-` Grid 示範 items the list-tools e2e pages through
// and forgets the stock imports (ListToolsSeeder). 404 outside the e2e suite (E2e::only): it wipes data.
Route::post('_demo/list-tools/reset', function () {
    E2e::only();
    (new ListToolsSeeder)->run();

    return response()->json(['ok' => true]);
})->name('brume.demo.list-tools.reset');

// Workbench only (e2e, not in the menu): puts the 60 seeded orders back exactly as a fresh seed writes them (other specs
// ship, delete and add orders), so the metrics e2e and its screenshots read the same figures on any day.
// 404 outside the e2e suite (E2e::only): it deletes every order.
Route::post('_demo/orders/reset', function () {
    E2e::only();
    Order::query()->delete();
    (new DatabaseSeeder)->seedOrders();

    return response()->json(['ok' => true]);
})->name('brume.demo.orders.reset');

// Workbench only (e2e, not in the menu): replaces the stored menu with the one imported from the workbench config, as
// `php artisan brume:menu-import --force` does. 404 outside the e2e suite (E2e::only): it deletes every menu row.
Route::post('_demo/menu/reset', function () {
    E2e::only();
    app(MenuImporter::class)->import();
    app(MenuBuilder::class)->flush();

    return response()->json(['ok' => true]);
})->name('brume.demo.menu.reset');

// Workbench only (e2e, not in the menu): 系統管理 → 設定 back to nothing stored (every value from config), the stored logo file
// deleted, and the demo roles back to PermissionSeeder's (the settings e2e grants 客服 brume.settings.view). 404 outside the
// e2e suite (E2e::only): it deletes every stored setting.
Route::post('_demo/settings/reset', function () {
    E2e::only();
    $logo = Brume::setting('brume.logo');
    if (is_string($logo)) {
        Storage::disk(config('brume.uploads.disk', 'public'))->delete($logo);
    }
    Setting::query()->delete();
    app(SettingsStore::class)->forget();
    (new PermissionSeeder)->run();

    return response()->json(['ok' => true]);
})->name('brume.demo.settings.reset');

// Workbench only (e2e, not in the menu): the 商品 rich text columns. `reset` puts the seeded values
// back on every DEMO product, `legacy` writes HTML straight into the database (as a
// migration from an older system would, skipping the sanitiser), and `raw` returns what is stored.
// `reset` and `legacy` answer 404 outside the e2e suite (E2e::only): they overwrite product data.
Route::post('_demo/rich-text/reset', function () {
    E2e::only();
    // Every DEMO product (legacy HTML may have been written to any of them), without touching updated_at.
    CatalogProduct::withoutTimestamps(function () {
        for ($i = 1; $i <= CatalogSeeder::PRODUCTS; $i++) {
            CatalogProduct::query()->where('identifier', sprintf('DEMO-%03d', $i))->firstOrFail()->forceFill(CatalogSeeder::richText($i))->save();
        }
    });

    return response()->json(['ok' => true]);
})->name('brume.demo.rich-text.reset');

Route::post('_demo/rich-text/legacy/{product}', function (Request $request, CatalogProduct $product) {
    E2e::only();
    $product->newQuery()->whereKey($product->getKey())->update(['description' => (string) $request->input('html')]);

    return response()->json(['ok' => true]);
})->name('brume.demo.rich-text.legacy');

Route::get('_demo/rich-text/raw/{product}', fn (CatalogProduct $product) => response()->json([
    'description' => $product->getRawOriginal('description'),
    'faqs' => $product->faqs,
    'sample' => CatalogSeeder::storefrontSample(),
    // The seeded sample as the sanitiser cleans it: what an untouched save must store.
    'sanitisedSample' => app(HtmlSanitizer::class)->clean(CatalogSeeder::storefrontSample()),
]))->name('brume.demo.rich-text.raw');

// Workbench only (e2e, not in the menu): 合作申請. `reset` puts the three seeded applications back and forgets every draft
// of the form; `claim-tax-id` stores an application with the given 統一編號 straight away (another user winning the race
// between a step check and the submit); `raw` returns the newest application with the given Email as stored and how
// many drafts of the form the signed-in user has. 404 outside the e2e suite (E2e::only).
$partnerForm = fn (): string => (string) Route::getRoutes()->getByName('brume.partner-applications.store')?->getAction(ResourceRouteRegistrar::ACTION_KEY);

Route::post('_demo/partner-applications/reset', function () use ($partnerForm) {
    E2e::only();
    PartnerApplication::query()->delete();
    DB::table('brume_form_drafts')->where('form', $partnerForm())->delete();
    (new PartnerApplicationSeeder)->run();

    return response()->json(['ok' => true]);
})->name('brume.demo.partner-applications.reset');

Route::post('_demo/partner-applications/claim-tax-id', function (Request $request) {
    E2e::only();
    PartnerApplication::query()->forceCreate([
        'type' => 'company', 'name' => '搶先申請', 'email' => 'first@example.test',
        'company_name' => '搶先一步有限公司', 'tax_id' => (string) $request->input('tax_id'),
    ]);

    return response()->json(['ok' => true]);
})->name('brume.demo.partner-applications.claim-tax-id');

Route::get('_demo/partner-applications/raw', function (Request $request) use ($partnerForm) {
    E2e::only();
    $record = PartnerApplication::query()->where('email', (string) $request->query('email'))->latest('id')->first();

    return response()->json([
        'record' => $record?->makeVisible('password')->toArray(),
        'drafts' => DB::table('brume_form_drafts')->where('form', $partnerForm())->where('user_id', (string) Auth::guard((string) config('brume.auth.guard'))->id())->count(),
    ]);
})->name('brume.demo.partner-applications.raw');

Route::get('category-options', static function (Request $request) {
    return (new Tree('categories'))
        ->nodes(ShowcaseItem::CATEGORY_TREE)
        ->searchTree((string) $request->string('q'), $request->integer('page', 1), 2);
})->name('brume.category-options')->permissionKey('grid-showcase');
