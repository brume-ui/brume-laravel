<?php

use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Workbench\App\Http\Controllers\CategoryBoardController;
use Workbench\App\Http\Controllers\CategoryEntryController;
use Workbench\App\Http\Controllers\DashboardController;
use Workbench\App\Http\Controllers\GridShowcaseController;
use Workbench\App\Http\Controllers\NavMenuController;
use Workbench\App\Http\Controllers\OrderController;
use Workbench\App\Http\Controllers\OrderSummaryController;
use Workbench\App\Http\Controllers\ProductCategoryController;
use Workbench\App\Http\Controllers\WidgetGalleryController;
use Workbench\App\Models\Order;
use Workbench\App\Models\ProductCategory;
use Workbench\App\Models\ShowcaseItem;
use Workbench\Database\Seeders\CatalogSeeder;
use Workbench\Database\Seeders\OrderingSeeder;

// The 自訂頁面 demos (their routes are only loaded by the dev server): the pages validate against the
// schema, the fragment routes answer, and the embedded category form saves through its own resource.

const FRAGMENT_HEADER = ['X-Brume-Fragment' => '1'];

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->group(function () {
        Route::get('', DashboardController::class)->name('brume.home');
        Route::get('users', fn () => '')->name('brume.users.index');
        Route::get('components', fn () => '')->name('brume.components');
        Route::brumeResource('orders', OrderController::class)->names('brume.orders');
        Route::brumeResource('nav-menus', NavMenuController::class)->names('brume.nav-menus');
        Route::brumeResource('grid-showcase', GridShowcaseController::class)->names('brume.grid-showcase');
        Route::brumeResource('product-categories', ProductCategoryController::class)->names('brume.product-categories');
        Route::get('widgets', WidgetGalleryController::class)->name('brume.widgets');
        Route::brumeResource('category-entries', CategoryEntryController::class)->names('brume.category-entries');
        Route::brumePage('category-board', CategoryBoardController::class)->name('brume.category-board');
        Route::brumePage('order-summary', OrderSummaryController::class)->name('brume.order-summary');
        Route::get('fragments/gallery-details', [WidgetGalleryController::class, 'details'])->name('brume.fragments.gallery-details');
        Route::get('fragments/order-history', [WidgetGalleryController::class, 'history'])->name('brume.fragments.order-history');
        Route::get('fragments/order-notes', [OrderSummaryController::class, 'notes'])->name('brume.fragments.order-notes');
        Route::get('fragments/fail/{kind}', [WidgetGalleryController::class, 'fail'])->whereIn('kind', ['server', 'missing', 'invalid'])->name('brume.fragments.fail');
    });
    Route::getRoutes()->refreshNameLookups();
});

function customPage($test, string $uri): array
{
    $envelope = $test->get($uri)->assertOk()->viewData('page')['props']['envelope'];
    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);

    return $envelope['page'];
}

it('validates every 自訂頁面 demo against PageEnvelope', function (string $uri) {
    $this->seed(CatalogSeeder::class);
    Order::factory()->count(8)->create();

    $page = customPage($this, $uri);

    expect($page['type'])->toBe('page');
})->with(['/admin/widgets', '/admin/order-summary', '/admin/category-board', '/admin']);

it('shows the home alert only while a showcase item is sold out', function () {
    ShowcaseItem::factory()->create(['stock' => 5]);
    $alerts = fn () => array_values(array_filter(customPage($this, '/admin')['body'], fn ($node) => $node['type'] === 'row' ? false : $node['type'] === 'alert'));
    $first = fn () => customPage($this, '/admin')['body'][0]['columns'][0]['children'][0]['type'];

    expect($first())->toBe('component');

    ShowcaseItem::factory()->create(['stock' => 0]);
    $body = customPage($this, '/admin')['body'];

    expect($body[0]['columns'][0]['children'][0])->toMatchArray(['type' => 'alert', 'tone' => 'warning'])
        ->and($body[0]['columns'][0]['children'][0]['text'])->toContain('1 項商品庫存為 0');
});

it('keeps the home page free of an alert in the wide layout without sold-out items', function () {
    Order::factory()->count(3)->create();

    $kinds = array_map(fn ($row) => $row['columns'][0]['children'][0]['name'] ?? $row['columns'][0]['children'][0]['type'], customPage($this, '/admin')['body']);

    expect($kinds)->toBe(['KpiRow', 'ChartCard', 'ChartCard']);
});

it('answers the demo fragments with the header and 404 without it', function () {
    Order::factory()->count(7)->create();

    foreach (['gallery-details', 'order-history', 'order-notes'] as $name) {
        $url = "/admin/fragments/{$name}";
        $this->getJson($url)->assertNotFound();
        expect(JsonSchema::errors($this->getJson($url, FRAGMENT_HEADER)->assertOk()->json(), 'FragmentResponse'))->toBe([]);
    }
    $first = $this->getJson('/admin/fragments/order-history', FRAGMENT_HEADER)->json();
    $second = $this->getJson('/admin/fragments/order-history?page=2', FRAGMENT_HEADER)->json();

    expect($first['page'])->toBe(1)->and($first['hasMore'])->toBeTrue()->and($first['nodes'][0]['rows'])->toHaveCount(5)
        ->and($second['page'])->toBe(2)->and($second['hasMore'])->toBeFalse()->and($second['nodes'][0]['rows'])->toHaveCount(2);
    // A hand-edited page number never becomes a 500.
    $this->getJson('/admin/fragments/order-history?page=abc', FRAGMENT_HEADER)->assertOk()->assertJsonPath('page', 1);
});

it('fails the fail routes the way their labels say', function () {
    $this->getJson('/admin/fragments/fail/server', FRAGMENT_HEADER)->assertStatus(500);
    $this->getJson('/admin/fragments/fail/missing', FRAGMENT_HEADER)->assertNotFound();
    $this->getJson('/admin/fragments/fail/invalid', FRAGMENT_HEADER)->assertOk()->assertJsonPath('nodes', 'not a list');
    expect(JsonSchema::errors($this->getJson('/admin/fragments/fail/invalid', FRAGMENT_HEADER)->json(), 'FragmentResponse'))->not->toBe([]);
    $this->getJson('/admin/fragments/fail/server')->assertNotFound();
    $this->getJson('/admin/fragments/fail/other', FRAGMENT_HEADER)->assertNotFound();
});

it('lets the embedded category form save, load options and upload through its own resource', function () {
    Storage::fake('brume_demo');
    $this->seed(CatalogSeeder::class);
    $form = customPage($this, '/admin/category-board')['body'][0]['columns'][1]['children'][0]['children'][0]['form'];

    expect($form['submit']['url'])->toBe('/admin/category-entries')
        ->and($form['uploadUrl'])->toBe('/admin/category-entries/_brume/upload')
        ->and($form['optionsUrl'] ?? null)->toBeNull();
    $select = collect($form['form']['nodes'])->firstWhere('field.name', 'parent_id')['field'];
    expect($select['remote']['url'])->toStartWith('/admin/category-entries/_brume/form-options');

    $options = $this->getJson($select['remote']['url'])->assertOk()->json('data');
    expect($options)->not->toBeEmpty();

    $upload = $this->post($form['uploadUrl'], ['field' => 'cover', 'file' => UploadedFile::fake()->image('cover.png', 8, 8)], ['Accept' => 'application/json'])->assertOk();

    $image = $this->post($form['uploadUrl'], ['field' => 'notes', 'file' => UploadedFile::fake()->image('inline.png', 8, 8)], ['Accept' => 'application/json'])->assertOk();
    expect($image->json('url'))->toContain('/brume/brume.category-entries/editor/');
    expect(collect($form['form']['nodes'])->pluck('field.name')->all())->toContain('notes', 'place');

    $saved = $this->postJson($form['submit']['url'], ['values' => [
        'name' => '示範新分類', 'parent_id' => $options[0]['value'], 'cover' => $upload->json(),
        'notes' => '<p>說明<strong>粗體</strong></p><script>alert(1)</script>', 'place' => ['lat' => '25.0339', 'lng' => '121.5645'],
    ], 'after' => 'list'])->assertOk();

    expect($saved->json('feedback'))->not->toHaveKey('redirect')
        ->and(ProductCategory::query()->where('name', '示範新分類')->first()?->parent_id)->toBe((int) $options[0]['value'])
        ->and(ProductCategory::query()->where('name', '示範新分類')->value('cover'))->not->toBeNull()
        ->and(ProductCategory::query()->where('name', '示範新分類')->value('notes'))->toBe('<p>說明<strong>粗體</strong></p>')
        ->and((float) ProductCategory::query()->where('name', '示範新分類')->value('map_lat'))->toBe(25.0339)
        ->and((float) ProductCategory::query()->where('name', '示範新分類')->value('map_lng'))->toBe(121.5645);
    $this->postJson($form['submit']['url'], ['values' => ['name' => '', 'parent_id' => null]])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('reorders the category tree through the page route, refreshing the stored paths, and 404s an unknown endpoint', function () {
    $this->seed(CatalogSeeder::class);
    $this->seed(OrderingSeeder::class);
    $grandchild = ProductCategory::create(['name' => '羽絨', 'parent_id' => 3]);

    $this->postJson('/admin/category-board/_brume/reorder', ['id' => 3, 'parent' => 2])->assertOk();

    expect(ProductCategory::findOrFail(3)->parent_id)->toBe(2)
        ->and($grandchild->fresh()->tree_path)->toStartWith(ProductCategory::findOrFail(3)->tree_path);
    $this->getJson('/admin/category-board/_brume/nothing')->assertNotFound();
});

it('refuses a category name that exists, through the embedded form submit URL', function () {
    $this->seed(CatalogSeeder::class);

    $this->postJson('/admin/category-entries', ['values' => ['name' => '服飾']])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('pages, searches and sorts the order Grid in the second tab through the page route', function () {
    Order::factory()->count(12)->sequence(fn ($sequence) => ['number' => sprintf('BR-T%03d', $sequence->index), 'amount' => 100 + $sequence->index])->create();

    $page = customPage($this, '/admin/order-summary?q=BR-T&sort=amount&page=2');

    expect($page['grid']['rows'])->toHaveCount(5)
        ->and($page['grid']['rows'][0]['number'])->toBe('BR-T005');
});
