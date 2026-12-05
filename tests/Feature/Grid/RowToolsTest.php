<?php

use Brume\Grid\Actions\Action;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\ListRules;
use Brume\Tests\Support\Models\ActionItem;
use Brume\Tests\Support\Models\CellItem;
use Brume\Tests\Support\Models\SortItem;
use Brume\Tests\Support\Models\TreeNode;
use Brume\Widgets\Button;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Modal;
use Brume\Widgets\Text;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

/**
 * /admin/rowed: shop 1's action items on a Route::brumeGrid page behind brume.auth; $declare adds
 * the row actions and tools under test.
 */
function rowToolRoutes(Closure $declare): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('rowed', function () use ($declare) {
            $grid = Grid::make(ActionItem::query()->where('shop_id', 1))->title('列工具');
            $grid->column('name')->primary();
            $grid->column('status');
            $declare($grid);

            return $grid;
        }));
}

function rowToolEnvelope(Closure $declare): array
{
    rowToolRoutes($declare);

    return test()->get('/admin/rowed')->assertOk()->viewData('page')['props']['envelope'];
}

function rowToolError(Closure $declare): string
{
    rowToolRoutes($declare);
    test()->withoutExceptionHandling();

    return thrownMessage(fn () => test()->get('/admin/rowed'), LogicException::class);
}

/** Every rule the list must keep: v0.json and the hand-written list rules. */
function expectValidList(array $envelope, ?array $list = null): void
{
    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([])
        ->and(ListRules::errors($list ?? $envelope['page']))->toBe([]);
}

/**
 * Items A and B of shop 1.
 *
 * @return array{0: ActionItem, 1: ActionItem}
 */
function rowToolItems(): array
{
    return [
        ActionItem::query()->create(['shop_id' => 1, 'name' => 'A']),
        ActionItem::query()->create(['shop_id' => 1, 'name' => 'B']),
    ];
}

function rowNoop(string $key, string $label): Action
{
    return Action::make($key, $label)->handle(fn () => null);
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
});

it('emits no row tools, order or _meta.tools for a grid with only actions', function () {
    rowToolItems();
    $envelope = rowToolEnvelope(fn (Grid $grid) => $grid->deletable()->rowActions(rowNoop('close', '結案')->visible(fn () => true)));
    $page = $envelope['page'];

    expect($page)->not->toHaveKey('rowTools')
        ->and($page)->not->toHaveKey('rowOrder')
        ->and($page)->not->toHaveKey('toolbar')
        ->and(collect($page['rows'])->every(fn (array $row) => ! isset($row['_meta']['tools'])))->toBeTrue();
    expectValidList($envelope);
});

it('declares row tools with default and given keys and orders them with the actions', function () {
    [$a, $b] = rowToolItems();
    $envelope = rowToolEnvelope(fn (Grid $grid) => $grid
        ->rowActions(
            rowNoop('close', '結案'),
            Button::make('查看', fn (ActionItem $row) => "/admin/items/{$row->id}")->newTab()->icon('eye')->tooltip('開新分頁')->variant('primary'),
            Modal::make('排序商品', '排序商品')->lazy(fn (ActionItem $row) => "/admin/items/{$row->id}/order")->size('lg')->key('sort-products'),
        )
        ->deletable()
        ->rowActions(
            DialogForm::make('調整庫存', fn (ActionItem $row) => "/admin/items/{$row->id}/stock")->exposed(),
            DialogTable::make('異動紀錄', '異動紀錄', '/admin/items/history')->variant('ghost'),
            rowNoop('lock', '鎖定'),
        ));
    $page = $envelope['page'];

    expect($page['rowTools'])->toBe([
        ['key' => 'link-1', 'kind' => 'link', 'label' => '查看', 'icon' => 'eye', 'tooltip' => '開新分頁', 'newTab' => true],
        ['key' => 'sort-products', 'kind' => 'modal', 'label' => '排序商品', 'title' => '排序商品', 'size' => 'lg'],
        ['key' => 'dialogForm-3', 'kind' => 'dialogForm', 'label' => '調整庫存', 'exposed' => true],
        ['key' => 'dialogTable-4', 'kind' => 'dialogTable', 'label' => '異動紀錄', 'title' => '異動紀錄'],
    ])
        ->and($page['rowOrder'])->toBe(['close', 'link-1', 'sort-products', 'dialogForm-3', 'dialogTable-4', 'lock', 'delete'])
        ->and(array_column($page['actions']['row'], 'key'))->toBe(['close', 'lock', 'delete'])
        ->and(array_column($page['rows'], '_meta', 'id'))->toBe([
            $a->id => ['tools' => [
                'link-1' => "/admin/items/{$a->id}",
                'sort-products' => "/admin/items/{$a->id}/order",
                'dialogForm-3' => "/admin/items/{$a->id}/stock",
                'dialogTable-4' => '/admin/items/history',
            ]],
            $b->id => ['tools' => [
                'link-1' => "/admin/items/{$b->id}",
                'sort-products' => "/admin/items/{$b->id}/order",
                'dialogForm-3' => "/admin/items/{$b->id}/stock",
                'dialogTable-4' => '/admin/items/history',
            ]],
        ]);
    expectValidList($envelope);
});

it('leaves a tool out of the rows its Closure returns null for', function () {
    [$a, $b] = rowToolItems();
    $envelope = rowToolEnvelope(fn (Grid $grid) => $grid->rowActions(
        Button::make('查看', fn (ActionItem $row) => $row->name === 'A' ? '/admin/items/a' : null),
        DialogForm::make('調整', fn (ActionItem $row) => null),
    ));
    $rows = array_column($envelope['page']['rows'], null, 'id');

    expect($rows[$a->id]['_meta'])->toBe(['tools' => ['link-0' => '/admin/items/a']])
        ->and($rows[$b->id])->not->toHaveKey('_meta');
    expectValidList($envelope);
});

describe('a bad row URL (Review Focus 2)', function () {
    $cases = [
        'javascript: link' => [fn () => Button::make('查看', fn (ActionItem $row) => $row->name === 'B' ? 'javascript:alert(1)' : '/admin/items/a'), 'link-0', 'javascript:alert(1)'],
        'protocol-relative link' => [fn () => Button::make('查看', fn (ActionItem $row) => $row->name === 'B' ? '//evil.example/x' : '/admin/items/a'), 'link-0', '//evil.example/x'],
        'relative path for a dialog form' => [fn () => DialogForm::make('調整', fn (ActionItem $row) => $row->name === 'B' ? 'orders/1' : '/admin/items/a'), 'dialogForm-0', 'orders/1'],
        'absolute URL for a lazy modal' => [fn () => Modal::make('排序', '排序')->lazy(fn (ActionItem $row) => $row->name === 'B' ? 'https://evil.example/x' : '/admin/items/a'), 'modal-0', 'https://evil.example/x'],
        'javascript: for a dialog table' => [fn () => DialogTable::make('紀錄', '紀錄', fn (ActionItem $row) => $row->name === 'B' ? 'javascript:alert(1)' : '/admin/items/a'), 'dialogTable-0', 'javascript:alert(1)'],
    ];

    it('throws in local, naming the grid, the tool and the URL', function (Closure $tool, string $key, string $url) {
        rowToolItems();
        app()->detectEnvironment(fn () => 'local');

        expect(rowToolError(fn (Grid $grid) => $grid->rowActions($tool())))->toContain('列工具')->toContain($key)->toContain($url);
    })->with($cases);

    it('reports once per request and leaves the tool out of that row elsewhere', function (Closure $tool, string $key) {
        [$a, $b] = rowToolItems();
        ActionItem::query()->create(['shop_id' => 1, 'name' => 'B']);
        Exceptions::fake();

        $envelope = rowToolEnvelope(fn (Grid $grid) => $grid->rowActions($tool()));
        $rows = array_column($envelope['page']['rows'], null, 'id');

        expect($rows[$a->id]['_meta']['tools'])->toBe([$key => '/admin/items/a'])
            ->and($rows[$b->id])->not->toHaveKey('_meta');
        Exceptions::assertReportedCount(1);
        expectValidList($envelope);
    })->with($cases);

    it('wraps a throwing Closure in local, naming the grid, the tool and the row', function () {
        [$a] = rowToolItems();
        app()->detectEnvironment(fn () => 'local');
        $original = new RuntimeException('route missing');

        rowToolRoutes(fn (Grid $grid) => $grid->rowActions(Button::make('查看', fn () => throw $original)));
        $this->withoutExceptionHandling();

        try {
            $this->get('/admin/rowed');
            $this->fail('Expected the Closure\'s exception to be rethrown.');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toContain('列表「列工具」')->toContain('「link-0」')->toContain("id 為 {$a->id} 的列")->toContain('route missing')
                ->and($e->getPrevious())->toBe($original);
        }
    });

    it('reports a throwing Closure once and leaves the tool out elsewhere', function () {
        [$a, $b] = rowToolItems();
        Exceptions::fake();

        $envelope = rowToolEnvelope(fn (Grid $grid) => $grid->rowActions(
            Button::make('查看', fn (ActionItem $row) => $row->name === 'A' ? '/admin/items/a' : throw new RuntimeException('route missing')),
            DialogForm::make('調整', fn (ActionItem $row) => null),
        ));
        $rows = array_column($envelope['page']['rows'], null, 'id');

        expect($rows[$a->id]['_meta']['tools'])->toBe(['link-0' => '/admin/items/a'])
            ->and($rows[$b->id])->not->toHaveKey('_meta');
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'route missing');
        expectValidList($envelope);
    });
});

it('sends the tools with the row a cell update answers', function () {
    $item = CellItem::query()->create(['shop_id' => 1, 'customer' => 'Ada']);
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('cells', function () {
            $grid = Grid::make(CellItem::query())->title('Cells');
            $grid->column('customer', '客戶')->editable(Editor::text());

            return $grid->rowActions(Button::make('查看', fn (CellItem $row) => "/admin/cells/{$row->id}"));
        }));

    $response = $this->patchJson("/admin/cells/_brume/cells/{$item->id}", ['column' => 'customer', 'value' => 'Eve'])->assertOk();

    expect($response->json('row._meta.tools'))->toBe(['link-0' => "/admin/cells/{$item->id}"])
        ->and(JsonSchema::errors($response->json(), 'CellUpdateResponse'))->toBe([]);
});

it('keeps the tools on the rows the list reloads after a row action', function () {
    [$a] = rowToolItems();
    rowToolRoutes(fn (Grid $grid) => $grid->rowActions(
        Action::make('close', '結案')->handle(function (Collection $models) {
            $models->each->update(['status' => 'done']);
        }),
        Button::make('查看', fn (ActionItem $row) => "/admin/items/{$row->id}"),
    ));

    $this->postJson('/admin/rowed/_brume/actions/close', ['target' => 'row', 'ids' => [$a->id]])->assertOk()->assertJsonPath('feedback.refresh', true);
    $envelope = $this->get('/admin/rowed')->viewData('page')['props']['envelope'];
    $rows = array_column($envelope['page']['rows'], null, 'id');

    expect($rows[$a->id]['status'])->toBe('done')
        ->and($rows[$a->id]['_meta']['tools'])->toBe(['link-1' => "/admin/items/{$a->id}"]);
    expectValidList($envelope);
});

it('gives the same widget passed twice one key per entry, in the order and the exposed count', function () {
    [$a] = rowToolItems();
    $view = Button::make('查看', fn (ActionItem $row) => "/admin/items/{$row->id}");
    $envelope = rowToolEnvelope(fn (Grid $grid) => $grid->rowActions(rowNoop('close', '結案'), $view, $view));
    $rows = array_column($envelope['page']['rows'], null, 'id');

    expect(array_column($envelope['page']['rowTools'], 'key'))->toBe(['link-1', 'link-2'])
        ->and($envelope['page']['rowOrder'])->toBe(['close', 'link-1', 'link-2'])
        ->and($rows[$a->id]['_meta']['tools'])->toBe(['link-1' => "/admin/items/{$a->id}", 'link-2' => "/admin/items/{$a->id}"]);
    expectValidList($envelope);

    app()->detectEnvironment(fn () => 'local');
    $adjust = DialogForm::make('調整', '/x')->exposed();

    expect(thrownMessage(fn () => Grid::make(ActionItem::class)->title('列工具')->rowActions(rowNoop('close', '結案')->exposed(), $adjust, $adjust), LogicException::class))
        ->toContain('close、dialogForm-1、dialogForm-2');
});

it('refuses a row modal with static content, explaining lazy()', function (Closure $modal) {
    expect(rowToolError(fn (Grid $grid) => $grid->rowActions($modal())))->toContain('列工具')->toContain('排序')->toContain('lazy()');
})->with([
    'body()' => [fn () => Modal::make('排序', '排序')->body(Text::make('x'))],
    'no content' => [fn () => Modal::make('排序', '排序')],
]);

it('refuses a row tool key taken by an action or another tool, naming it', function (Closure $declare, string $key) {
    expect(rowToolError($declare))->toContain('列工具')->toContain("「{$key}」");
})->with([
    'an action key' => [fn (Grid $grid) => $grid->rowActions(rowNoop('close', '結案'), Button::make('查看', '/x')->key('close')), 'close'],
    'an action declared after the tool' => [fn (Grid $grid) => $grid->rowActions(Button::make('查看', '/x')->key('close'))->rowActions(rowNoop('close', '結案')), 'close'],
    'another tool key' => [fn (Grid $grid) => $grid->rowActions(Button::make('查看', '/x')->key('view'), DialogForm::make('改', '/y')->key('view')), 'view'],
    'a default key given to another tool' => [fn (Grid $grid) => $grid->rowActions(Button::make('查看', '/x')->key('dialogForm-1'), DialogForm::make('改', '/y')), 'dialogForm-1'],
    'the delete of deletable()' => [fn (Grid $grid) => $grid->rowActions(Button::make('查看', '/x')->key('delete'))->deletable(), 'delete'],
]);

it('counts exposed row tools in the limit of two exposed row actions in local', function () {
    app()->detectEnvironment(fn () => 'local');

    $message = thrownMessage(fn () => Grid::make(ActionItem::class)->title('列工具')->rowActions(
        rowNoop('close', '結案')->exposed(),
        DialogForm::make('調整', '/x')->exposed(),
        rowNoop('lock', '鎖定')->exposed(),
    ), LogicException::class);

    expect($message)->toContain('列工具')->toContain('最多 2 個')->toContain('close、dialogForm-1、lock');
});

it('allows two exposed entries, and an exposed(false) tool', function () {
    app()->detectEnvironment(fn () => 'local');

    $grid = Grid::make(ActionItem::class)->rowActions(
        rowNoop('close', '結案')->exposed(),
        DialogForm::make('調整', '/x')->exposed(),
        Button::make('查看', '/y')->exposed()->exposed(false),
    );

    expect($grid)->toBeInstanceOf(Grid::class);
});

it('emits markup in labels and titles as plain text (Review Focus 5)', function () {
    rowToolItems();
    $envelope = rowToolEnvelope(fn (Grid $grid) => $grid->rowActions(
        Button::make('<script>alert(1)</script>', '/admin/x')->tooltip('<b>t</b>'),
        DialogTable::make('<img src=x onerror=alert(1)>', '<img src=x onerror=alert(2)>', '/admin/y'),
    ));

    expect($envelope['page']['rowTools'])->toBe([
        ['key' => 'link-0', 'kind' => 'link', 'label' => '<script>alert(1)</script>', 'tooltip' => '<b>t</b>'],
        ['key' => 'dialogTable-1', 'kind' => 'dialogTable', 'label' => '<img src=x onerror=alert(1)>', 'title' => '<img src=x onerror=alert(2)>'],
    ]);
    expectValidList($envelope);
});

it('still refuses a bad string URL when the widget is built', function () {
    expect(thrownMessage(fn () => Button::make('查看', 'javascript:alert(1)')))->toContain('Button')
        ->and(thrownMessage(fn () => Button::make('查看', '//evil.example/x')))->toContain('Button')
        ->and(thrownMessage(fn () => DialogForm::make('改', 'orders/1')))->toContain('DialogForm')
        ->and(thrownMessage(fn () => Modal::make('排序', '排序')->lazy('https://evil.example/x')))->toContain('Modal')
        ->and(thrownMessage(fn () => DialogTable::make('紀錄', '紀錄', '//evil.example/x')))->toContain('DialogTable');
});

it('emits the same row tool data on a tree grid', function () {
    $root = TreeNode::query()->create(['shop_id' => 1, 'name' => '根', 'order' => 1]);
    $child = TreeNode::query()->create(['shop_id' => 1, 'name' => '子', 'parent_id' => $root->id, 'order' => 1]);
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('tree', function () {
            $grid = Grid::make(TreeNode::query()->where('shop_id', 1))->title('樹');
            $grid->column('name', '名稱')->primary();

            return $grid->treeView()->rowActions(
                rowNoop('close', '結案'),
                Modal::make('排序商品', '排序商品')->lazy(fn (TreeNode $row) => "/admin/tree/{$row->id}/order"),
            );
        }));

    $envelope = $this->get('/admin/tree')->assertOk()->viewData('page')['props']['envelope'];
    $rows = array_column($envelope['page']['rows'], null, 'id');

    expect($envelope['page']['rowTools'])->toBe([['key' => 'modal-1', 'kind' => 'modal', 'label' => '排序商品', 'title' => '排序商品']])
        ->and($envelope['page']['rowOrder'])->toBe(['close', 'modal-1'])
        ->and($rows[$root->id]['_meta'])->toBe(['tools' => ['modal-1' => "/admin/tree/{$root->id}/order"], 'parent' => null])
        ->and($rows[$child->id]['_meta'])->toBe(['tools' => ['modal-1' => "/admin/tree/{$child->id}/order"], 'parent' => $root->id]);
    expectValidList($envelope);
});

it('leaves a tool out of the tree rows its Closure returns null for', function () {
    $root = TreeNode::query()->create(['shop_id' => 1, 'name' => '根', 'order' => 1]);
    $child = TreeNode::query()->create(['shop_id' => 1, 'name' => '子', 'parent_id' => $root->id, 'order' => 1]);
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('tree', function () {
            $grid = Grid::make(TreeNode::query()->where('shop_id', 1))->title('樹');
            $grid->column('name', '名稱')->primary();

            return $grid->treeView()->rowActions(
                Button::make('查看', fn (TreeNode $row) => $row->name === '根' ? "/admin/tree/{$row->id}" : null),
            );
        }));

    $envelope = $this->get('/admin/tree')->assertOk()->viewData('page')['props']['envelope'];
    $rows = array_column($envelope['page']['rows'], null, 'id');

    expect($envelope['page']['rowTools'])->toBe([['key' => 'link-0', 'kind' => 'link', 'label' => '查看']])
        ->and($envelope['page']['rowOrder'])->toBe(['link-0'])
        ->and($rows[$root->id]['_meta'])->toBe(['tools' => ['link-0' => "/admin/tree/{$root->id}"], 'parent' => null])
        ->and($rows[$child->id]['_meta'])->toBe(['parent' => $root->id])
        ->and($rows[$child->id]['_meta'])->not->toHaveKey('tools');
    expectValidList($envelope);
});

it('emits the same row tool data on an orderable grid', function () {
    $item = SortItem::query()->create(['shop_id' => 1, 'name' => '一', 'sort' => 1]);
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('sorted', function () {
            $grid = Grid::make(SortItem::query())->title('排序');
            $grid->column('name', '名稱')->primary();

            return $grid->orderable('sort')->rowActions(Button::make('查看', fn (SortItem $row) => "/admin/sorted/{$row->id}"));
        }));

    $envelope = $this->get('/admin/sorted')->assertOk()->viewData('page')['props']['envelope'];

    expect($envelope['page']['rowTools'])->toBe([['key' => 'link-0', 'kind' => 'link', 'label' => '查看']])
        ->and($envelope['page']['rowOrder'])->toBe(['link-0'])
        ->and($envelope['page']['rows'][0]['_meta'])->toBe(['tools' => ['link-0' => "/admin/sorted/{$item->id}"]]);
    expectValidList($envelope);
});
