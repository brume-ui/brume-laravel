<?php

use Brume\Facades\Brume;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\Role;
use Brume\Models\Setting;
use Brume\Settings\SettingsStore;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\ListRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Workbench\App\Http\Controllers\DashboardController;
use Workbench\App\Models\CatalogProduct;
use Workbench\App\Models\Order;
use Workbench\App\Models\ProductCategory;
use Workbench\App\Models\ShowcaseItem;
use Workbench\App\Models\StockImport;
use Workbench\App\Support\E2e;
use Workbench\Database\Seeders\CatalogSeeder;
use Workbench\Database\Seeders\DatabaseSeeder;
use Workbench\Database\Seeders\ListToolsSeeder;
use Workbench\Database\Seeders\PermissionSeeder;

use function Orchestra\Testbench\workbench_path;

// The 列表工具 demos: Grid 示範 (fixed columns, header groups, toolbar tools, the 調整庫存 row form),
// 商品分類 (row tools, one absent on top-level rows) and the dropdown action on 訂單摘要's Grid. The whole
// workbench route file is loaded, as the dev server loads it.

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->group(function () {
        Route::get('', DashboardController::class)->name('brume.home');
        require workbench_path('routes', 'brume.php');
    });
    Route::getRoutes()->refreshNameLookups();
});

/** The list (or the page holding the list) at $uri, checked against PageEnvelope and the hand-written list rules. */
function listToolsPage(string $uri): array
{
    $envelope = test()->get($uri)->assertOk()->viewData('page')['props']['envelope'];
    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);

    return $envelope['page'];
}

/** The list schema of the one Grid somewhere in a page. */
function listToolsGrid(array $node): ?array
{
    if (isset($node['columns'], $node['actions'])) {
        return $node;
    }
    foreach ($node as $child) {
        if (is_array($child) && ($found = listToolsGrid($child)) !== null) {
            return $found;
        }
    }

    return null;
}

it('gives Grid 示範 its fixed columns, two header groups, toolbar tools and the 調整庫存 row form', function () {
    (new ListToolsSeeder)->run();

    $page = listToolsPage('/admin/grid-showcase?q=LT-&sort=price');

    expect(ListRules::errors($page))->toBe([])
        ->and(array_column($page['toolbar'], 'type'))->toBe(['dropdown', 'button', 'dialogForm', 'dialogTable'])
        ->and($page['toolbar'][0]['items'])->toBe([
            ['type' => 'link', 'label' => '廚房用品', 'href' => '/admin/grid-showcase?filter%5Bcategory%5D=kitchen'],
            ['type' => 'link', 'label' => '燈具', 'href' => '/admin/grid-showcase?filter%5Bcategory%5D=lighting'],
            ['type' => 'divider'],
            ['type' => 'action', 'key' => 'count_sold_out'],
        ])
        ->and($page['toolbar'][2]['url'])->toBe('/admin/stock-imports/create')
        ->and($page['toolbar'][3]['url'])->toBe('/admin/fragments/stock-imports')
        ->and($page['columnGroups'])->toBe([
            ['label' => '銷售', 'keys' => ['price', 'stock']],
            ['label' => '人氣', 'keys' => ['rating', 'views']],
        ])
        ->and(array_values(array_filter(array_map(fn (array $column) => isset($column['fixed']) ? [$column['key'], $column['fixed']] : null, $page['columns']))))
        ->toBe([['name', 'left'], ['released_at', 'right']])
        ->and($page['rowTools'])->toHaveCount(1)
        ->and($page['rowTools'][0])->toMatchArray(['key' => 'adjust_stock', 'kind' => 'dialogForm', 'label' => '調整庫存', 'exposed' => true]);

    $first = $page['rows'][0];
    expect($first['sku'])->toBe('LT-001')
        ->and($first['_meta']['tools'])->toBe(['adjust_stock' => "/admin/showcase-stock/{$first['id']}/edit"])
        ->and($page['pagination']['total'])->toBe(ListToolsSeeder::COUNT)
        ->and($page['pagination']['lastPage'])->toBe(3);
});

it('keeps the focused Grid 示範 examples free of the list tools', function () {
    $page = listToolsPage('/admin/grid-showcase?example=grid.query.json');

    expect($page)->not->toHaveKey('toolbar')
        ->and($page)->not->toHaveKey('columnGroups')
        ->and($page)->not->toHaveKey('rowTools');
});

it('runs the 檢查缺貨 dropdown action and asks for a reload', function () {
    ShowcaseItem::factory()->create(['stock' => 0]);

    $this->postJson('/admin/grid-showcase/_brume/actions/count_sold_out', ['target' => 'tool', 'ids' => []])->assertOk()
        ->assertJsonPath('feedback.toast', ['type' => 'warning', 'message' => '有 1 項商品缺貨'])
        ->assertJsonPath('feedback.refresh', true);
});

it('exports Grid 示範 with 「群組／欄名」 on the grouped columns only', function () {
    (new ListToolsSeeder)->run();

    $response = $this->get('/admin/grid-showcase/_brume/export?q=LT-001&export_scope=all')->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'list-tools-xlsx-');
    file_put_contents($path, $response->streamedContent());
    $reader = new Reader;
    try {
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
    } finally {
        $reader->close();
        unlink($path);
    }

    expect($rows)->toHaveCount(2)
        ->and(array_slice($rows[0], 0, 2))->toBe(['品名', '貨號'])
        ->and($rows[0])->toContain('銷售／售價（NT$）', '銷售／庫存', '人氣／評分', '人氣／瀏覽數', '上市日')
        ->and(array_filter($rows[0], fn ($heading) => str_contains((string) $heading, '／')))->toHaveCount(4);
});

it('imports a stock CSV through the toolbar form, records it and lists it in 匯入紀錄', function () {
    Storage::fake(config('brume.uploads.disk', 'public'));
    Storage::fake(config('brume.uploads.temp_disk', 'local'));
    (new ListToolsSeeder)->run();

    $this->getJson('/admin/stock-imports/create', ['X-Brume-Form' => '1'])->assertOk()->assertJsonPath('page.presentation', 'modal');
    $csv = UploadedFile::fake()->createWithContent('stock.csv', "貨號,庫存\nLT-001,7\nLT-002,abc\nNO-SUCH,3\nLT-003,0\n");
    $upload = $this->post('/admin/stock-imports/_brume/upload', ['field' => 'file', 'file' => $csv], ['Accept' => 'application/json'])->assertOk();

    $this->postJson('/admin/stock-imports', ['values' => ['file' => $upload->json(), 'note' => '盤點']])->assertOk()
        ->assertJsonPath('feedback.toast.message', '已更新 2 項商品的庫存，略過 2 行');

    expect(ShowcaseItem::query()->where('sku', 'LT-001')->value('stock'))->toBe(7)
        ->and(ShowcaseItem::query()->where('sku', 'LT-003')->value('stock'))->toBe(0)
        ->and(StockImport::query()->sole()->only(['note', 'updated_count', 'skipped_count']))->toBe(['note' => '盤點', 'updated_count' => 2, 'skipped_count' => 2]);

    $log = $this->getJson('/admin/fragments/stock-imports', ['X-Brume-Fragment' => '1'])->assertOk()->json();
    expect(json_encode($log, JSON_UNESCAPED_UNICODE))->toContain('盤點');
    $this->getJson('/admin/fragments/stock-imports')->assertNotFound();
});

it('saves the 調整庫存 row form on its own resource', function () {
    $item = ShowcaseItem::factory()->create(['stock' => 40]);

    $this->getJson("/admin/showcase-stock/{$item->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->assertJsonPath('page.presentation', 'modal');
    $this->putJson("/admin/showcase-stock/{$item->id}", ['values' => ['stock' => -1]])->assertUnprocessable()->assertJsonValidationErrors('stock');
    $this->putJson("/admin/showcase-stock/{$item->id}", ['values' => ['stock' => 5]])->assertOk();

    expect($item->fresh()->stock)->toBe(5);
});

/** Runs $test with BRUME_E2E=1, as e2e/serve.sh sets it, and unsets it afterwards. */
function asE2e(Closure $test): void
{
    putenv(E2e::FLAG.'=1');
    try {
        $test();
    } finally {
        putenv(E2e::FLAG);
    }
}

it('puts the list-tools rows back on every run of ListToolsSeeder', function () {
    (new ListToolsSeeder)->run();
    ShowcaseItem::query()->where('sku', 'LT-041')->update(['stock' => 1]);
    StockImport::query()->create(['file' => 'x.csv']);

    asE2e(fn () => $this->postJson('/admin/_demo/list-tools/reset')->assertOk());

    expect(ShowcaseItem::query()->where('sku', 'like', 'LT-%')->count())->toBe(ListToolsSeeder::COUNT)
        ->and(ShowcaseItem::query()->where('sku', 'LT-041')->value('stock'))->toBe(91)
        ->and(StockImport::query()->count())->toBe(0);
});

it('puts the settings back to nothing stored, deletes the logo file and restores the demo roles', function () {
    Storage::fake('public');
    Storage::disk('public')->put('brume/settings/logo.png', 'png');
    (new PermissionSeeder)->run();
    $support = Role::query()->where('slug', 'support')->sole();
    $seeded = $support->permissions();
    $support->syncPermissions([...$seeded, 'brume.settings.view']);
    app(SettingsStore::class)->put(['brume.name' => '別的名字', 'brume.logo' => 'brume/settings/logo.png', 'shop.phone' => '02-1234']);

    asE2e(fn () => $this->postJson('/admin/_demo/settings/reset')->assertOk());

    expect(Setting::query()->count())->toBe(0)
        ->and(Brume::setting('brume.name'))->toBeNull()
        ->and(Storage::disk('public')->exists('brume/settings/logo.png'))->toBeFalse()
        ->and($support->fresh()->permissions())->toEqualCanonicalizing($seeded);

    putenv(E2e::FLAG);
    app(SettingsStore::class)->put(['brume.name' => '試用者的名字']);
    $this->postJson('/admin/_demo/settings/reset')->assertNotFound();
    expect(Brume::setting('brume.name'))->toBe('試用者的名字');
});

it('answers the data-wiping demo resets with a 404 and touches nothing outside the e2e suite', function () {
    (new ListToolsSeeder)->run();
    (new DatabaseSeeder)->seedOrders();
    ShowcaseItem::query()->where('sku', 'LT-041')->update(['stock' => 1]);
    StockImport::query()->create(['file' => 'x.csv']);
    Order::factory()->create(['customer' => '試用者自己建的']);
    putenv(E2e::FLAG);

    $this->postJson('/admin/_demo/list-tools/reset')->assertNotFound();
    $this->postJson('/admin/_demo/orders/reset')->assertNotFound();
    putenv(E2e::FLAG.'=0');
    $this->postJson('/admin/_demo/orders/reset')->assertNotFound();
    putenv(E2e::FLAG);

    expect(ShowcaseItem::query()->where('sku', 'LT-041')->value('stock'))->toBe(1)
        ->and(StockImport::query()->count())->toBe(1)
        ->and(Order::query()->where('customer', '試用者自己建的')->exists())->toBeTrue()
        ->and(Order::query()->count())->toBe(DatabaseSeeder::ORDERS + 1);
});

it('answers the rich-text demo writes with a 404 and touches nothing outside the e2e suite', function () {
    $this->seed(CatalogSeeder::class);
    $product = CatalogProduct::query()->where('identifier', 'DEMO-001')->firstOrFail();
    $product->newQuery()->whereKey($product->getKey())->update(['description' => '<p>試用者自己寫的</p>']);
    putenv(E2e::FLAG);

    $this->postJson('/admin/_demo/rich-text/reset')->assertNotFound();
    $this->postJson("/admin/_demo/rich-text/legacy/{$product->id}", ['html' => '<p>legacy</p>'])->assertNotFound();
    putenv(E2e::FLAG.'=0');
    $this->postJson('/admin/_demo/rich-text/reset')->assertNotFound();
    putenv(E2e::FLAG);

    expect($product->fresh()->getRawOriginal('description'))->toBe('<p>試用者自己寫的</p>');
});

it('writes and resets the rich-text columns through the e2e demo routes', function () {
    $this->seed(CatalogSeeder::class);
    $product = CatalogProduct::query()->where('identifier', 'DEMO-001')->firstOrFail();
    $seeded = $product->getRawOriginal('description');

    asE2e(fn () => $this->postJson("/admin/_demo/rich-text/legacy/{$product->id}", ['html' => '<p>legacy</p>'])->assertOk());
    expect($product->fresh()->getRawOriginal('description'))->toBe('<p>legacy</p>');

    asE2e(fn () => $this->postJson('/admin/_demo/rich-text/reset')->assertOk());
    expect($product->fresh()->getRawOriginal('description'))->toBe($seeded);
});

it('puts the seeded orders back through the e2e reset route', function () {
    (new DatabaseSeeder)->seedOrders();
    $orders = fn () => Order::query()->orderBy('number')->get(['number', 'customer', 'amount', 'status'])->toArray();
    $fresh = $orders();
    Order::query()->limit(5)->delete();
    Order::factory()->create(['customer' => '別的規格建立的']);

    asE2e(fn () => $this->postJson('/admin/_demo/orders/reset')->assertOk());

    expect($orders())->toBe($fresh);
});

it('gives 商品分類 its row tools, without 上層分類 on a top-level row or 分類商品 on an empty one', function () {
    $this->seed(CatalogSeeder::class);
    $empty = ProductCategory::query()->create(['name' => '空分類', 'parent_id' => 2]);

    $page = listToolsPage('/admin/product-categories');
    $tools = collect($page['rows'])->mapWithKeys(fn (array $row) => [$row['name'] => $row['_meta']['tools'] ?? []]);

    expect(ListRules::errors($page))->toBe([])
        ->and(array_column($page['rowTools'], 'key'))->toBe(['modal-0', 'link-1', 'parent', 'dialogForm-3'])
        ->and(array_column($page['rowTools'], 'kind'))->toBe(['modal', 'link', 'link', 'dialogForm'])
        ->and($tools['服飾'])->toBe([
            'modal-0' => '/admin/fragments/category-products/1',
            'link-1' => '/admin/products?filter%5Bcategory_id%5D=1',
            'dialogForm-3' => '/admin/category-entries/1/edit',
        ])
        ->and($tools['外套']['parent'])->toBe('/admin/product-categories/1/edit')
        ->and($tools['空分類'])->toBe([
            'link-1' => "/admin/products?filter%5Bcategory_id%5D={$empty->id}",
            'parent' => '/admin/product-categories/2/edit',
            'dialogForm-3' => "/admin/category-entries/{$empty->id}/edit",
        ]);

    $fragment = $this->getJson('/admin/fragments/category-products/1', ['X-Brume-Fragment' => '1'])->assertOk()->json();
    expect(json_encode($fragment, JSON_UNESCAPED_UNICODE))->toContain('「服飾」共有')->toContain('DEMO-');
    $this->getJson('/admin/fragments/category-products/1')->assertNotFound();
});

it('runs the 訂單摘要 dropdown action on the page route only with its form filled in', function () {
    Order::factory()->count(6)->create();

    $grid = listToolsGrid(listToolsPage('/admin/order-summary#summary=recent'));

    expect(ListRules::errors($grid))->toBe([])
        ->and($grid['toolbar'])->toHaveCount(1)
        ->and($grid['toolbar'][0]['items'])->toBe([
            ['type' => 'link', 'label' => '只看待付款', 'href' => '/admin/order-summary?filter%5Bstatus%5D=pending#summary=recent'],
            ['type' => 'link', 'label' => '只看已付款', 'href' => '/admin/order-summary?filter%5Bstatus%5D=paid#summary=recent'],
            ['type' => 'divider'],
            ['type' => 'action', 'key' => 'handover'],
        ])
        ->and(collect($grid['actions']['tools'])->firstWhere('key', 'handover'))->toHaveKeys(['confirm', 'form']);

    $this->postJson('/admin/order-summary/_brume/actions/handover', ['target' => 'tool', 'ids' => [], 'input' => ['memo' => '']])
        ->assertUnprocessable()->assertJsonValidationErrors('memo');
    $this->postJson('/admin/order-summary/_brume/actions/handover', ['target' => 'tool', 'ids' => [], 'input' => ['memo' => '三號倉盤點']])->assertOk()
        ->assertJsonPath('feedback.toast.message', '已記下交接備註：三號倉盤點');
});

it('redirects Grid 示範 (a resource index) past its last page to the last page, search and sort kept', function () {
    (new ListToolsSeeder)->run();

    $this->get('/admin/grid-showcase?q=LT-&sort=price&page=7')->assertRedirect('http://localhost/admin/grid-showcase?q=LT-&sort=price&page=3');

    $page = listToolsPage('/admin/grid-showcase?q=LT-&sort=price&page=3');
    expect($page['pagination']['page'])->toBe(3)
        ->and(array_column($page['rows'], 'sku'))->toBe(['LT-041']);
});
