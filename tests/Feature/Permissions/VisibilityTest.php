<?php

use Brume\BrumeServiceProvider;
use Brume\Grid\Actions\Action;
use Brume\Tests\Support\Models\TreeNode;
use Brume\Widgets\Button;
use Illuminate\Support\Facades\Exceptions;
use Workbench\App\Models\Order;

const VIS_FORBIDDEN = ['message' => '你沒有權限使用這個功能'];

beforeEach(function () {
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/visibility-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
});

/** The serialized page (`envelope.page`) of $uri as the given user sees it. */
function visPage(string $uri): array
{
    $response = test()->get($uri)->assertOk();

    return $response->viewData('page')['props']['envelope']['page'];
}

/** @return list<string> */
function visKeys(array $defs): array
{
    return array_column($defs, 'key');
}

/** @return array<string, array<string, mixed>> the list's columns by key */
function visColumns(array $list): array
{
    return array_column($list['columns'], null, 'key');
}

/** Labels of the toolbar's widget nodes and action keys. */
function visToolbar(array $list): array
{
    return array_map(fn (array $node) => $node['type'] === 'action' ? 'action:'.$node['key'] : ($node['label'] ?? $node['trigger']['label']), $list['toolbar'] ?? []);
}

it('shows a super admin every node', function () {
    Order::factory()->create();
    $this->actingAs(brumeUser(), 'brume');

    $list = visPage('/admin/orders');

    expect($list['resource'])->toHaveKeys(['createUrl', 'editUrl'])
        ->and($list['rows'][0]['_meta'])->toHaveKey('editUrl')
        ->and(visKeys($list['actions']['row']))->toBe(['refund', 'note', 'delete'])
        ->and(visKeys($list['actions']['batch']))->toBe(['archive', 'delete'])
        ->and(visKeys($list['actions']['tools']))->toBe(['sync', 'recalc'])
        ->and(visKeys($list['rowTools']))->toBe(['invoice', 'peek'])
        ->and(visToolbar($list))->toBe(['action:sync', '出貨報表', '說明', '更多', '退款工具'])
        ->and($list)->toHaveKeys(['export', 'quickCreate'])
        ->and(visColumns($list)['status'])->toHaveKey('editor')
        ->and(visColumns($list)['customer'])->toHaveKey('editor');
});

it('leaves out of the list everything a view-only role may not use', function () {
    Order::factory()->create();
    $this->actingAs(brumeUserWith(['orders.view']), 'brume');

    $list = visPage('/admin/orders');

    expect($list['resource'])->not->toHaveKey('createUrl')
        ->and($list['resource'])->not->toHaveKey('editUrl')
        ->and($list['rows'][0]['_meta'] ?? [])->not->toHaveKey('editUrl')
        ->and(visKeys($list['actions']['row']))->toBe([])
        ->and(visKeys($list['actions']['batch']))->toBe([])
        ->and(visKeys($list['actions']['tools']))->toBe([])
        ->and(visKeys($list['rowTools']))->toBe(['peek'])
        ->and($list['rowOrder'])->toBe(['peek'])
        ->and(visToolbar($list))->toBe(['說明', '更多'])
        ->and(collect($list['toolbar'])->firstWhere('type', 'dropdown')['items'])->toBe([['type' => 'link', 'label' => '匯入紀錄', 'href' => '/admin/imports']])
        ->and($list)->not->toHaveKey('export')
        ->and($list)->not->toHaveKey('quickCreate')
        ->and(visColumns($list)['status'])->not->toHaveKey('editor')
        ->and(visColumns($list)['customer'])->not->toHaveKey('editor')
        ->and(visColumns($list)['status']['label'])->toBe('Status');
});

it('shows the create button and quick create with create', function () {
    $this->actingAs(brumeUserWith(['orders.view', 'orders.create']), 'brume');

    $list = visPage('/admin/orders');

    expect($list['resource'])->toHaveKey('createUrl')
        ->and($list['resource'])->not->toHaveKey('editUrl')
        ->and($list)->toHaveKey('quickCreate')
        ->and($list)->not->toHaveKey('export');
});

it('shows the edit link, update-level actions and editable columns with update', function () {
    Order::factory()->create();
    $this->actingAs(brumeUserWith(['orders.view', 'orders.update']), 'brume');

    $list = visPage('/admin/orders');

    expect($list['resource'])->toHaveKey('editUrl')
        ->and($list['resource'])->not->toHaveKey('createUrl')
        ->and($list['rows'][0]['_meta'])->toHaveKey('editUrl')
        ->and(visKeys($list['actions']['row']))->toBe(['note'])
        ->and(visKeys($list['actions']['batch']))->toBe(['archive'])
        ->and(visKeys($list['actions']['tools']))->toBe(['recalc'])
        ->and(visToolbar($list))->toBe(['說明', '更多'])
        ->and(collect(collect($list['toolbar'])->firstWhere('type', 'dropdown')['items'])->pluck('type')->all())->toBe(['link', 'divider', 'action'])
        ->and(visColumns($list)['status'])->toHaveKey('editor')
        // customer is marked permission('ship'): update alone is not enough.
        ->and(visColumns($list)['customer'])->not->toHaveKey('editor');
});

it('shows row and batch delete with delete, and export with export', function () {
    $this->actingAs(brumeUserWith(['orders.view', 'orders.delete']), 'brume');
    $list = visPage('/admin/orders');
    expect(visKeys($list['actions']['row']))->toBe(['delete'])
        ->and(visKeys($list['actions']['batch']))->toBe(['delete'])
        ->and($list)->not->toHaveKey('export');

    $this->actingAs(brumeUserWith(['orders.view', 'orders.export']), 'brume');
    $list = visPage('/admin/orders');
    expect($list)->toHaveKey('export')
        ->and(visKeys($list['actions']['row']))->toBe([]);
});

it('lets a role with a custom permission but no update run that action and see it (R5)', function () {
    $id = Order::factory()->create()->id;
    $this->actingAs(brumeUserWith(['orders.view', 'orders.refund']), 'brume');

    $list = visPage('/admin/orders');
    expect(visKeys($list['actions']['row']))->toBe(['refund'])
        ->and(visKeys($list['actions']['tools']))->toBe(['sync'])
        ->and(visKeys($list['rowTools']))->toBe(['invoice', 'peek'])
        ->and(visToolbar($list))->toBe(['action:sync', '說明', '更多', '退款工具']);

    $this->postJson('/admin/orders/_brume/actions/refund', ['target' => 'row', 'ids' => [$id]])
        ->assertOk()->assertJsonPath('feedback.toast.message', '已退款');
    $this->postJson('/admin/orders/_brume/actions/sync', ['target' => 'tool', 'ids' => []])
        ->assertOk()->assertJsonPath('feedback.toast.message', '已同步');
    // Everything else still needs update.
    $this->postJson('/admin/orders/_brume/actions/note', ['target' => 'row', 'ids' => [$id]])
        ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);
});

it('hides the custom action and refuses its endpoint without the permission, update or not', function () {
    $id = Order::factory()->create()->id;
    $this->actingAs(brumeUserWith(['orders.view', 'orders.update']), 'brume');

    $list = visPage('/admin/orders');
    expect(visKeys($list['actions']['row']))->not->toContain('refund');

    $this->postJson('/admin/orders/_brume/actions/refund', ['target' => 'row', 'ids' => [$id]])
        ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);
    $this->postJson('/admin/orders/_brume/actions/sync', ['target' => 'tool', 'ids' => []])
        ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);
    $this->postJson('/admin/orders/_brume/actions/note', ['target' => 'row', 'ids' => [$id]])->assertOk();
});

it('answers 403 for a denied action that exists and 404 for an unknown one', function () {
    $id = Order::factory()->create()->id;
    $this->actingAs(brumeUserWith(['orders.view']), 'brume');

    $this->postJson('/admin/orders/_brume/actions/note', ['target' => 'row', 'ids' => [$id]])->assertForbidden();
    $this->postJson('/admin/orders/_brume/actions/delete', ['target' => 'batch', 'ids' => [$id]])->assertForbidden();
    $this->postJson('/admin/orders/_brume/actions/recalc', ['target' => 'tool', 'ids' => []])->assertForbidden();
    $this->postJson('/admin/orders/_brume/actions/nope', ['target' => 'row', 'ids' => [$id]])->assertNotFound();
    expect(Order::query()->whereKey($id)->exists())->toBeTrue();
});

it('refuses an editable column marked with a permission the role lacks', function () {
    $order = Order::factory()->create();

    $this->actingAs(brumeUserWith(['orders.view', 'orders.update']), 'brume');
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'customer', 'value' => '王小明'])
        ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'paid'])->assertOk();
    expect($order->fresh()->customer)->not->toBe('王小明');

    $this->actingAs(brumeUserWith(['orders.view', 'orders.update', 'orders.ship']), 'brume');
    expect(visColumns(visPage('/admin/orders'))['customer'])->toHaveKey('editor');
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'customer', 'value' => '王小明'])->assertOk();
    expect($order->fresh()->customer)->toBe('王小明');
});

it('offers 新增子項 only with create, and refuses its endpoint without it', function () {
    $root = TreeNode::query()->create(['shop_id' => 1, 'name' => '根', 'parent_id' => null, 'order' => 1]);

    $this->actingAs(brumeUserWith(['nodes.view', 'nodes.update']), 'brume');
    expect(visKeys(visPage('/admin/nodes')['actions']['row']))->not->toContain('add-child');
    $this->postJson('/admin/nodes/_brume/actions/add-child', ['target' => 'row', 'ids' => [$root->id]])
        ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);

    $this->actingAs(brumeUserWith(['nodes.view', 'nodes.create']), 'brume');
    expect(visKeys(visPage('/admin/nodes')['actions']['row']))->toContain('add-child');
    $this->postJson('/admin/nodes/_brume/actions/add-child', ['target' => 'row', 'ids' => [$root->id]])->assertOk();
});

it('leaves out page buttons and card tools marked with a permission the role lacks', function () {
    $this->actingAs(brumeUserWith(['desk.view']), 'brume');

    $page = visPage('/admin/desk');
    $buttons = collect($page['body'][0]['columns'][0]['children'])->pluck('label')->all();
    $tools = collect($page['body'][1]['columns'][0]['children'][0]['tools'])->map(fn ($tool) => $tool['label'] ?? $tool['trigger']['label'])->all();

    expect($buttons)->toBe(['打開'])
        ->and($tools)->toBe(['首頁'])
        // The grid's action defaults to desk.update, which the page never declared (R2): left out, no exception.
        ->and($page['grid']['actions']['row'])->toBe([]);

    $id = Order::factory()->create()->id;
    $this->postJson('/admin/desk/_brume/actions/close', ['target' => 'row', 'ids' => [$id]])->assertForbidden();
});

it('shows page buttons by relative and full name to a role holding the permission', function () {
    $this->actingAs(brumeUserWith(['desk.view', 'desk.sync']), 'brume');

    $page = visPage('/admin/desk');

    expect(collect($page['body'][0]['columns'][0]['children'])->pluck('label')->all())->toBe(['同步', '打開'])
        ->and(collect($page['body'][1]['columns'][0]['children'][0]['tools'])->map(fn ($tool) => $tool['label'] ?? $tool['trigger']['label'])->all())->toBe(['同步設定', '首頁']);
});

it('throws for a permission name the catalog lacks in local and testing', function (string $uri, string $message) {
    $this->withoutExceptionHandling();
    $this->actingAs(brumeUser(), 'brume');

    expect(thrownMessage(fn () => $this->get($uri), LogicException::class))->toContain($message);
})->with([
    'relative, made absolute with the route key' => ['/admin/broken', '「broken.nope」'],
    'relative on a route without a key' => ['/admin/plain', '「sync」'],
]);

it('names the route in the unknown-name error', function () {
    $this->withoutExceptionHandling();
    $this->actingAs(brumeUser(), 'brume');

    expect(thrownMessage(fn () => $this->get('/admin/broken'), LogicException::class))->toContain('broken');
});

it('reports an unknown permission name elsewhere and treats it as denied, super admins included', function () {
    Exceptions::fake();
    app()->detectEnvironment(fn () => 'production');
    $this->actingAs(brumeUser(), 'brume');

    $page = visPage('/admin/broken');

    expect(collect($page['body'][0]['columns'][0]['children'])->pluck('label')->all())->toBe(['留下']);
    Exceptions::assertReported(fn (LogicException $e) => str_contains($e->getMessage(), 'broken.nope'));
});

it('reports an unknown name once per request, however many nodes carry it', function () {
    Exceptions::fake();
    app()->detectEnvironment(fn () => 'production');
    $this->actingAs(brumeUser(), 'brume');

    visPage('/admin/broken');

    // Two buttons carry permission('nope'): one report.
    Exceptions::assertReportedCount(1);
});

it('refuses a malformed permission name when it is declared', function (string $name) {
    expect(fn () => Action::make('x', 'X')->permission($name))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Button::make('x', '/x')->permission($name))->toThrow(InvalidArgumentException::class);
})->with(['Refund', 'orders.', '.refund', 'orders refund', '']);

it('keeps the declared name as given', function () {
    expect(Action::make('x', 'X')->permission('refund')->requiredPermission())->toBe('refund')
        ->and(Action::make('x', 'X')->permission('orders.refund')->requiredPermission())->toBe('orders.refund')
        ->and(Action::make('x', 'X')->requiredPermission())->toBeNull();
});

it('lets a role with the column permission but no update edit that column only (R6)', function () {
    $order = Order::factory()->create(['status' => 'pending']);
    $this->actingAs(brumeUserWith(['orders.view', 'orders.ship']), 'brume');

    $columns = visColumns(visPage('/admin/orders'));
    expect($columns['customer'])->toHaveKey('editor')
        ->and($columns['status'])->not->toHaveKey('editor');

    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'customer', 'value' => '林小華'])->assertOk();
    expect($order->fresh()->customer)->toBe('林小華');

    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'paid'])
        ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);
    expect($order->fresh()->status)->toBe('pending');
});

it('gives a view-only role no editors and refuses every cell edit', function () {
    $order = Order::factory()->create(['status' => 'pending']);
    $this->actingAs(brumeUserWith(['orders.view']), 'brume');

    expect(array_filter(visColumns(visPage('/admin/orders')), fn (array $column) => isset($column['editor'])))->toBe([]);

    foreach (['customer' => '林小華', 'status' => 'paid'] as $column => $value) {
        $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => $column, 'value' => $value])
            ->assertForbidden()->assertExactJson(VIS_FORBIDDEN);
    }
    // Refused before the body is read.
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}")->assertForbidden();
    expect($order->fresh()->status)->toBe('pending');
});

it('offers dragging and 調整順序 only with update', function () {
    $this->actingAs(brumeUserWith(['sorts.view']), 'brume');
    $list = visPage('/admin/sorts');
    expect($list['endpoints'])->not->toHaveKey('reorder')
        ->and($list)->not->toHaveKey('ordering');

    $this->actingAs(brumeUserWith(['sorts.view', 'sorts.update']), 'brume');
    $list = visPage('/admin/sorts');
    expect($list['endpoints'])->toHaveKey('reorder')
        ->and($list['ordering']['mode'])->toBe('list');
});

it('keeps a tree laid out as a tree but without dragging for a role without update', function () {
    TreeNode::query()->create(['shop_id' => 1, 'name' => '根', 'parent_id' => null, 'order' => 1]);

    $this->actingAs(brumeUserWith(['nodes.view']), 'brume');
    $list = visPage('/admin/nodes');
    expect($list['endpoints'])->not->toHaveKey('reorder')
        ->and($list['ordering']['mode'])->toBe('tree');

    $this->actingAs(brumeUserWith(['nodes.view', 'nodes.update']), 'brume');
    expect(visPage('/admin/nodes')['endpoints'])->toHaveKey('reorder');
});
