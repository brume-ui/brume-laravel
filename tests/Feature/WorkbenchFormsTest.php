<?php

use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Map\Geocoder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Workbench\App\Http\Controllers\GridShowcaseController;
use Workbench\App\Http\Controllers\OrderController;
use Workbench\App\Models\Order;
use Workbench\App\Models\ShowcaseItem;
use Workbench\App\Providers\WorkbenchServiceProvider;
use Workbench\App\Support\FakeGeocoder;

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->group(function () {
        Route::brumeResource('orders', OrderController::class)->names('brume.orders');
        Route::brumeResource('grid-showcase', GridShowcaseController::class)->names('brume.grid-showcase');
        gridShowcaseToolRoutes();
    });
});

it('serves real order modal fields and persists normal and quick creates', function () {
    $this->getJson('/admin/orders/create', ['X-Brume-Form' => '1'])->assertOk()->assertJsonPath('page.presentation', 'modal')->assertJsonPath('page.after.options', ['list', 'edit', 'create']);
    $this->postJson('/admin/orders', ['values' => ['customer' => '', 'amount' => '100']])->assertUnprocessable()->assertJsonValidationErrors('customer');
    $this->postJson('/admin/orders', ['values' => ['customer' => '表單客戶', 'amount' => '1250', 'status' => 'paid', 'category' => '家居', 'note' => '電話確認']])->assertOk()->assertJsonPath('feedback.toast.message', '已新增訂單');
    $order = Order::query()->where('customer', '表單客戶')->firstOrFail();
    expect($order->number)->not->toBeEmpty();
    expect($order->note)->toBe('電話確認');
    $before = Order::count();
    $this->postJson('/admin/orders/_brume/quick-create', ['values' => ['customer' => '快速客戶']])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    expect(Order::count())->toBe($before);
    $this->postJson('/admin/orders/_brume/quick-create', ['values' => ['customer' => '快速客戶', 'amount' => '80']])->assertOk();
    expect(Order::query()->where('customer', '快速客戶')->firstOrFail()->amount)->toBe(80);
    expect(Order::query()->where('customer', '快速客戶')->firstOrFail()->status)->toBe('pending');
});

it('requires a cancellation reason and restricts the action to open orders', function () {
    $order = Order::factory()->create(['status' => 'paid']);
    $body = ['target' => 'row', 'ids' => [$order->id]];
    $this->postJson('/admin/orders/_brume/actions/cancel', $body + ['input' => ['reason' => '']])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson('/admin/orders/_brume/actions/cancel', $body + ['input' => ['reason' => '客戶取消']])->assertOk();
    expect($order->fresh()->status)->toBe('cancelled')->and($order->fresh()->note)->toContain('客戶取消');
    $this->postJson('/admin/orders/_brume/actions/cancel', $body + ['input' => ['reason' => '再次取消']])->assertForbidden();
});

it('offers cancellation in the reloaded quick-created row and persists its validated reason', function () {
    $id = $this->postJson('/admin/orders/_brume/quick-create', ['values' => ['customer' => '選單驗收客戶', 'amount' => '80']])
        ->assertOk()->json('id');
    $page = $this->get('/admin/orders')->assertOk()->viewData('page')['props']['envelope']['page'];
    $row = collect($page['rows'])->firstWhere('id', $id);
    $cancel = collect($page['actions']['row'])->firstWhere('key', 'cancel');
    expect($row['customer'])->toBe('選單驗收客戶')
        ->and($row['status'])->toBe('pending')
        ->and($row['_meta']['actions'])->toContain('cancel')
        ->and($cancel['label'])->toBe('取消訂單')
        ->and($cancel['exposed'] ?? false)->toBeFalse()
        ->and($cancel['form']['fields'][0]['name'])->toBe('reason');

    $body = ['target' => 'row', 'ids' => [$id]];
    $this->postJson('/admin/orders/_brume/actions/cancel', $body + ['input' => ['reason' => '']])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    expect(Order::findOrFail($id)->status)->toBe('pending');
    $this->postJson('/admin/orders/_brume/actions/cancel', $body + ['input' => ['reason' => '客戶要求取消']])->assertOk();
    expect(Order::findOrFail($id)->status)->toBe('cancelled')
        ->and(Order::findOrFail($id)->note)->toBe('取消原因：客戶要求取消');
    $reloaded = $this->get('/admin/orders')->assertOk()->viewData('page')['props']['envelope']['page'];
    $cancelled = collect($reloaded['rows'])->firstWhere('id', $id);
    expect($cancelled['status'])->toBe('cancelled')
        ->and($cancelled['_meta']['actions'])->not->toContain('cancel');
});

it('serves the seven showcase sections and protects featured names and hidden passwords', function () {
    $create = $this->getJson('/admin/grid-showcase/create', ['X-Brume-Form' => '1'])->assertOk()->assertJsonPath('page.presentation', 'page');
    expect(array_column($create->json('page.form.nodes'), 'title'))->toBe(['基本資料', '銷售', '媒體', '其他欄位', '結構型欄位', 'Markdown 與地圖', '其他']);
    $item = ShowcaseItem::factory()->create(['is_featured' => true, 'secret_note' => 'hidden secret']);
    $edit = $this->getJson("/admin/grid-showcase/{$item->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->assertJsonPath('page.values.secret_note', '');
    expect($edit->getContent())->not->toContain('hidden secret');
    // children.0 is the read-only id; name follows it.
    expect($edit->json('page.form.nodes.0.children.0.field.name'))->toBe('id')->and($edit->json('page.form.nodes.0.children.1.field.readOnly'))->toBeTrue();
    $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => array_replace($edit->json('page.values'), ['name' => 'tamper', 'sku' => 'tamper', 'secret_note' => '', 'tags' => ['custom'], 'price' => '1280.50'])])->assertOk();
    expect($item->fresh()->name)->toBe($item->name)->and($item->fresh()->secret_note)->toBe('hidden secret')->and($item->fresh()->tags)->toBe(['custom'])->and($item->fresh()->price)->toBe('1280.50');
});

it('creates a showcase with complete model defaults, validates unique sku and edits fractional prices', function () {
    $item = ShowcaseItem::factory()->create(['is_featured' => false]);
    $values = ['name' => '測試新品', 'sku' => $item->sku, 'slogan' => '每日好用', 'category' => 'kitchen', 'status' => 'pending', 'price' => '1280.50', 'stock' => 2, 'rating' => '4.5', 'is_active' => true, 'tags' => ['gift'], 'released_at' => '2026-10-31', 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'], 'meta' => ['color' => 'teal', 'note' => '附註']];
    $this->postJson('/admin/grid-showcase', ['values' => $values])->assertUnprocessable()->assertJsonValidationErrors('sku');
    $values['sku'] = 'TASK22-NEW';
    $this->postJson('/admin/grid-showcase', ['values' => $values])->assertOk()->assertJsonPath('urls.view', '/admin/grid-showcase?q=TASK22-NEW');
    $saved = ShowcaseItem::query()->where('sku', 'TASK22-NEW')->firstOrFail();
    expect($saved->starts_at->format('Y-m-d'))->toBe('2026-11-01')->and($saved->meta)->toMatchArray(['color' => 'teal', 'note' => '附註']);
    $this->patchJson("/admin/grid-showcase/_brume/cells/{$saved->id}", ['column' => 'price', 'value' => '1280.5'])->assertOk()->assertJsonPath('row.price', '1,280.50');
});

it('archives demo cover gallery and documents and reloads exact gallery order and extras', function () {
    // Exercise actual dev-server config application; do not bypass it with test-only defaults.
    app()->instance('env', 'local');
    try {
        (new WorkbenchServiceProvider(app()))->register();
    } finally {
        app()->instance('env', 'testing');
    }
    expect(config('brume.uploads.disk'))->toBe('brume_demo');
    Storage::fake('brume_demo');
    $values = $this->getJson('/admin/grid-showcase/create', ['X-Brume-Form' => '1'])->assertOk()->json('page.values');
    $tokens = [];
    foreach (['cover', 'gallery', 'gallery', 'documents'] as $i => $field) {
        $file = $field === 'documents' ? UploadedFile::fake()->createWithContent('readme.txt', 'demo document') : UploadedFile::fake()->image("image{$i}.png");
        $tokens[] = $this->post('/admin/grid-showcase/_brume/upload', ['field' => $field, 'file' => $file], ['Accept' => 'application/json'])->assertOk()->json('token');
    }
    $values = array_replace($values, ['price' => '100.00', 'stock' => 2, 'rating' => '4.0', 'name' => '上傳商品', 'sku' => 'TASK22-UPLOAD', 'slogan' => '真實保存', 'cover' => ['token' => $tokens[0]], 'gallery' => [['token' => $tokens[2], 'extra' => ['link' => 'https://example.test/second']], ['token' => $tokens[1], 'extra' => ['link' => 'https://example.test/first']]], 'documents' => [['token' => $tokens[3]]]]);
    $id = $this->postJson('/admin/grid-showcase', ['values' => $values])->assertOk()->json('id');
    $saved = ShowcaseItem::findOrFail($id);
    expect(array_column(array_column($saved->gallery, 'extra'), 'link'))->toBe(['https://example.test/second', 'https://example.test/first']);
    foreach ([$saved->cover, ...array_column($saved->gallery, 'path'), ...$saved->documents] as $path) {
        Storage::disk('brume_demo')->assertExists($path);
    }
    $loaded = $this->getJson("/admin/grid-showcase/{$id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json('page.values');
    expect(array_column($loaded['gallery'], 'path'))->toBe(array_column($saved->gallery, 'path'));
    expect(array_column(array_column($loaded['gallery'], 'extra'), 'link'))->toBe(['https://example.test/second', 'https://example.test/first']);
    expect($loaded['cover']['url'])->toBeString();
});

it('returns a field error for a cleared showcase rating on a complete submission', function (string $mode) {
    $item = $mode === 'edit' ? ShowcaseItem::factory()->create(['is_featured' => false, 'rating' => '3.5']) : null;
    $url = $item === null ? '/admin/grid-showcase/create' : "/admin/grid-showcase/{$item->id}/edit";
    $values = $this->getJson($url, ['X-Brume-Form' => '1'])->assertOk()->json('page.values');
    $values = array_replace($values, ['price' => '100.00', 'stock' => 2, 'name' => '評分驗收商品', 'sku' => 'TASK22-NULL-RATING', 'slogan' => '完整表單', 'rating' => null]);
    $before = ShowcaseItem::query()->count();
    $response = $item === null
        ? $this->postJson('/admin/grid-showcase', ['values' => $values])
        : $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => $values]);
    $response->assertUnprocessable()->assertJsonValidationErrors('rating');
    expect(array_keys($response->json('errors')))->toBe(['rating'])
        ->and(ShowcaseItem::query()->count())->toBe($before);
    if ($item !== null) {
        expect($item->fresh()->rating)->toBe('3.5')->and($item->fresh()->sku)->toBe($item->sku);
    }
})->with(['create', 'edit']);

it('saves an optional empty showcase color and serializes the actual grid reload', function (string $mode) {
    $item = $mode === 'edit' ? ShowcaseItem::factory()->create(['is_featured' => false]) : null;
    $url = $item === null ? '/admin/grid-showcase/create' : "/admin/grid-showcase/{$item->id}/edit";
    $values = $this->getJson($url, ['X-Brume-Form' => '1'])->assertOk()->json('page.values');
    $values = array_replace($values, ['price' => '100.00', 'stock' => 2, 'rating' => '4.0', 'name' => '無顏色驗收商品', 'sku' => 'TASK22-NULL-COLOR', 'slogan' => '完整表單']);
    $values['meta']['color'] = null;
    $response = $item === null
        ? $this->postJson('/admin/grid-showcase', ['values' => $values])
        : $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => $values]);
    $id = $response->assertOk()->json('id');
    expect(ShowcaseItem::findOrFail($id)->meta['color'])->toBeNull();
    $page = $this->get('/admin/grid-showcase?q=TASK22-NULL-COLOR')->assertOk()->viewData('page')['props']['envelope']['page'];
    expect($page['rows'])->toHaveCount(1)
        ->and($page['rows'][0]['id'])->toBe($id)
        ->and($page['rows'][0]['meta.color'])->toBeNull()
        ->and($page['rows'][0]['_meta']['content']['specs']['rows'][2])->toBe(['label' => '顏色', 'value' => '—']);
})->with(['create', 'edit']);

it('supplies real row edit URLs and modal forms for order primary-cell links', function () {
    $order = Order::factory()->create(['number' => 'TASK22-LINK-CONTRACT']);
    $page = $this->get('/admin/orders?q=TASK22-LINK-CONTRACT')->assertOk()->viewData('page')['props']['envelope']['page'];
    expect($page['rows'])->toHaveCount(1)
        ->and($page['rows'][0]['number'])->toBe($order->number)
        ->and($page['rows'][0]['_meta']['editUrl'])->toBe("/admin/orders/{$order->id}/edit")
        ->and($page['resource']['presentation'])->toBe('modal');
    $this->getJson($page['rows'][0]['_meta']['editUrl'], ['X-Brume-Form' => '1'])->assertOk()
        ->assertJsonPath('page.presentation', 'modal')->assertJsonPath('page.record.id', $order->id)
        ->assertJsonPath('page.record.label', $order->number);
});

it('starts required numeric create fields empty while retaining stored zeros on edit', function () {
    $product = $this->getJson('/admin/grid-showcase/create', ['X-Brume-Form' => '1'])->assertOk();
    foreach (['price', 'stock', 'rating'] as $name) {
        $product->assertJsonPath("page.values.$name", null);
    }
    $this->getJson('/admin/orders/create', ['X-Brume-Form' => '1'])->assertOk()->assertJsonPath('page.values.amount', null);
    $item = ShowcaseItem::factory()->create(['price' => 0, 'stock' => 0, 'rating' => 0]);
    $edit = $this->getJson("/admin/grid-showcase/{$item->id}/edit", ['X-Brume-Form' => '1'])->assertOk();
    expect((float) $edit->json('page.values.price'))->toBe(0.0)
        ->and($edit->json('page.values.stock'))->toBe(0)
        ->and((float) $edit->json('page.values.rating'))->toBe(0.0);
});

it('saves the showcase Markdown text and map point, and an untouched save leaves the row alone', function () {
    $item = ShowcaseItem::factory()->create(['is_featured' => false, 'description_md' => "## 標題\n\n- [x] 項目", 'store_lat' => '25.0339000', 'store_lng' => '121.5645000']);
    $edit = $this->getJson("/admin/grid-showcase/{$item->id}/edit", ['X-Brume-Form' => '1'])->assertOk();
    expect($edit->json('page.values.description_md'))->toBe("## 標題\n\n- [x] 項目")
        ->and($edit->json('page.values.store'))->toBe(['lat' => '25.0339', 'lng' => '121.5645']);
    $types = collect($edit->json('page.form.nodes'))->firstWhere('title', 'Markdown 與地圖')['children'];
    expect(array_column(array_column($types, 'field'), 'type'))->toBe(['markdown', 'map'])
        ->and($types[0]['field']['images']['maxSize'])->toBeInt();

    $values = $edit->json('page.values');
    // The factory row's other JSON columns are normalised by a first save; only the new columns are asserted.
    $dirty = [];
    ShowcaseItem::updating(function ($model) use (&$dirty) {
        $dirty = array_keys($model->getDirty());
    });
    $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => $values])->assertOk();
    expect($dirty)->not->toContain('store_lat')->not->toContain('store_lng')->not->toContain('description_md');

    $changed = array_replace($values, ['description_md' => "第一行  \r\n第二行", 'store' => ['lat' => '+25.060', 'lng' => '121.50']]);
    $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => $changed])->assertOk();
    expect($item->fresh()->description_md)->toBe("第一行  \n第二行")
        ->and((float) $item->fresh()->store_lat)->toBe(25.06)->and((float) $item->fresh()->store_lng)->toBe(121.5);

    $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => array_replace($values, ['description_md' => " \n ", 'store' => ['lat' => '', 'lng' => '']])])->assertOk();
    expect($item->fresh()->description_md)->toBeNull()->and($item->fresh()->store_lat)->toBeNull();
    $this->putJson("/admin/grid-showcase/{$item->id}", ['values' => array_replace($values, ['store' => ['lat' => '91', 'lng' => '']])])
        ->assertUnprocessable()->assertJsonValidationErrors(['store.lat', 'store.lng']);
});

it('answers the workbench geocode search from the fixed list when the fake geocoder is bound', function () {
    $this->app->bind(Geocoder::class, FakeGeocoder::class);
    $this->getJson('/admin/_brume/geocode?'.http_build_query(['q' => '車站']))->assertOk()->assertJsonCount(3, 'results')->assertJsonPath('results.0.lat', '25.0478');
    $this->getJson('/admin/_brume/geocode?'.http_build_query(['q' => '查無此地']))->assertOk()->assertJsonCount(0, 'results');
    $this->getJson('/admin/_brume/geocode?'.http_build_query(['q' => '太頻繁']))->assertStatus(429);
    $this->getJson('/admin/_brume/geocode?'.http_build_query(['q' => '上游故障']))->assertStatus(502);
});

it('serves one fixed PNG for every workbench map tile', function () {
    Route::prefix('admin')->middleware(config('brume.route.middleware'))->group(Orchestra\Testbench\workbench_path('routes', 'brume.php'));
    $response = $this->get('/admin/_demo/tile/15/27500/14000.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and(substr($response->getContent(), 1, 3))->toBe('PNG');
    $this->get('/admin/_demo/tile/a/b/c.png')->assertNotFound();
});

it('points the map tiles at the workbench only under the e2e switch', function () {
    $tiles = config('brume.map.tiles.url');
    expect($tiles)->toBe('https://tile.openstreetmap.org/{z}/{x}/{y}.png');
    // The switch is read by boot(), which does nothing under Pest; the method it calls does the work.
    (new WorkbenchServiceProvider(app()))->useFakeMapServices();
    expect(config('brume.map.tiles.url'))->toBe('/admin/_demo/tile/{z}/{x}/{y}.png')
        ->and(config('brume.map.tiles.attribution'))->toBe('示範圖磚')
        ->and(app(Geocoder::class))->toBeInstanceOf(FakeGeocoder::class);
});
