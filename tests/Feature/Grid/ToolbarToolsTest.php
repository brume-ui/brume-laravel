<?php

use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Page\Page;
use Brume\Page\PageContext;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\ListRules;
use Brume\Tests\Support\Models\ActionItem;
use Brume\Tests\Support\Models\CellItem;
use Brume\Widgets\Button;
use Brume\Widgets\Card;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Dropdown;
use Brume\Widgets\Modal;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * /admin/tooled: shop 1's action items on a Route::brumeGrid page behind brume.auth; $declare adds
 * the tools under test.
 */
function toolbarRoutes(Closure $declare): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('tooled', function () use ($declare) {
            $grid = Grid::make(ActionItem::query()->where('shop_id', 1))->title('工具列表');
            $grid->column('name')->primary();
            $grid->column('status');
            $declare($grid);

            return $grid;
        }));
}

function toolbarEnvelope(Closure $declare): array
{
    toolbarRoutes($declare);

    return test()->get('/admin/tooled')->assertOk()->viewData('page')['props']['envelope'];
}

/** The message of the declaration error the page load throws. */
function toolbarError(Closure $declare): string
{
    toolbarRoutes($declare);
    test()->withoutExceptionHandling();

    return thrownMessage(fn () => test()->get('/admin/tooled'), LogicException::class);
}

/** Every kind of Action the grid had before the list tools: rows, batch, tools, delete, editUrl. */
function actionsOnlyGrid(Grid $grid): Grid
{
    return $grid->deletable()
        ->editUrl(fn (ActionItem $row) => $row->name === 'A' ? '/admin/items/a/edit' : null)
        ->rowActions(
            Action::make('close', '結案')->icon('check')->exposed()->shortcut('c')->visible(fn (ActionItem $row) => $row->name === 'A')->handle(fn () => null),
            Action::make('lock', '鎖定')->danger()->confirm('鎖定這筆？')->handle(fn () => null),
        )
        ->batchActions(Action::make('close', '結案')->confirm('結案 {count} 筆？', '結案後會通知客戶。', '結案')->handle(fn () => null))
        ->tools(Action::make('sync', '同步')->icon('refresh-cw')->handle(fn () => null))
        ->tools(Action::make('import', '匯入')->form(fn (Form $form) => $form->text('note', '備註'), '匯入資料', '開始匯入')->handle(fn () => null));
}

/** The list with each row id replaced by its position, so the fixture holds on any database. */
function withPositionalIds(array $page): array
{
    foreach ($page['rows'] as $i => $row) {
        $page['rows'][$i]['id'] = $i;
    }

    return $page;
}

/** The list an actions-only grid emitted before the list tools (written from commit a181498). */
function actionsOnlyFixture(): string
{
    return rtrim((string) file_get_contents(__DIR__.'/../../fixtures/grid/actions-only.json'));
}

function toolbarItems(): void
{
    ActionItem::query()->create(['shop_id' => 1, 'name' => 'A']);
    ActionItem::query()->create(['shop_id' => 1, 'name' => 'B']);
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
});

it('emits exactly the pre-change list for a grid whose tools are only Actions', function () {
    toolbarItems();
    $envelope = toolbarEnvelope(fn (Grid $grid) => actionsOnlyGrid($grid));
    $page = $envelope['page'];

    expect($page)->not->toHaveKey('toolbar')
        ->and($page)->not->toHaveKey('rowTools')
        ->and($page)->not->toHaveKey('rowOrder')
        ->and(array_column($page['actions']['tools'], 'key'))->toBe(['sync', 'import'])
        ->and(json_encode(withPositionalIds($page), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        ->toBe(actionsOnlyFixture())
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
});

it('lists the toolbar in call order across tools() calls, each action once in actions.tools', function () {
    toolbarItems();
    $envelope = toolbarEnvelope(fn (Grid $grid) => $grid
        ->tools(
            Action::make('sync', '同步')->handle(fn () => null),
            Button::make('新增問答', '/admin/qas/create?order=1')->icon('plus')->variant('primary')->key('ignored')->exposed(),
        )
        ->tools(
            Dropdown::make('＋新增')->icon('plus')
                ->link('紅利點數', '/admin/points/create?type=bonus')
                ->divider()
                ->action(Action::make('import-defaults', '匯入預設值')->confirm('匯入預設值？')->handle(fn () => null)),
            DialogForm::make('上傳物流單', '/admin/orders/shipping-upload')->key('ignored-too'),
            Modal::make('說明', '匯入格式')->body(Text::make('每列一筆')),
            DialogTable::make('匯入紀錄', '最近的匯入', '/admin/orders/imports')->exposed(),
            Action::make('export-all', '全部匯出')->handle(fn () => null),
        ));
    $page = $envelope['page'];

    expect($page['toolbar'])->toBe([
        ['type' => 'action', 'key' => 'sync'],
        ['type' => 'button', 'label' => '新增問答', 'href' => '/admin/qas/create?order=1', 'variant' => 'primary', 'icon' => 'plus'],
        ['type' => 'dropdown', 'trigger' => ['label' => '＋新增', 'icon' => 'plus'], 'items' => [
            ['type' => 'link', 'label' => '紅利點數', 'href' => '/admin/points/create?type=bonus'],
            ['type' => 'divider'],
            ['type' => 'action', 'key' => 'import-defaults'],
        ]],
        ['type' => 'dialogForm', 'trigger' => ['label' => '上傳物流單'], 'url' => '/admin/orders/shipping-upload'],
        ['type' => 'modal', 'trigger' => ['label' => '說明'], 'title' => '匯入格式', 'children' => [['type' => 'text', 'text' => '每列一筆']]],
        ['type' => 'dialogTable', 'trigger' => ['label' => '匯入紀錄'], 'title' => '最近的匯入', 'url' => '/admin/orders/imports'],
        ['type' => 'action', 'key' => 'export-all'],
    ])
        ->and(array_column($page['actions']['tools'], 'key'))->toBe(['sync', 'import-defaults', 'export-all'])
        ->and($page['actions']['tools'][1]['confirm'])->toBe(['title' => '匯入預設值？', 'confirmLabel' => '匯入預設值'])
        ->and($page)->not->toHaveKey('rowTools')
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([])
        ->and(ListRules::errors($page))->toBe([]);
});

it('runs a dropdown action through the action endpoint as a tool', function () {
    toolbarItems();
    $calls = new ArrayObject;
    toolbarRoutes(fn (Grid $grid) => $grid->tools(
        Dropdown::make('更多')->action(Action::make('import-defaults', '匯入預設值')->handle(function (Collection $models) use ($calls) {
            $calls[] = $models->count();
        })),
    ));

    $response = $this->postJson('/admin/tooled/_brume/actions/import-defaults', ['target' => 'tool', 'ids' => []])->assertOk();

    expect($calls->getArrayCopy())->toBe([0])
        ->and(JsonSchema::errors($response->json(), 'ActionResponse'))->toBe([])
        ->and($response->json('feedback.toast.message'))->toBe('已完成「匯入預設值」');
});

it('refuses the same action key twice in the toolbar, dropdowns included, naming the grid and key', function (Closure $declare) {
    expect(toolbarError($declare))->toContain('工具列表')->toContain('sync');
})->with([
    'direct, then in a dropdown' => [fn (Grid $grid) => $grid->tools(Action::make('sync', '同步'))->tools(Dropdown::make('更多')->action(Action::make('sync', '再同步')))],
    'in a dropdown, then direct' => [fn (Grid $grid) => $grid->tools(Dropdown::make('更多')->action(Action::make('sync', '同步')), Action::make('sync', '再同步'))],
    'in two dropdowns' => [fn (Grid $grid) => $grid->tools(Dropdown::make('一')->action(Action::make('sync', '同步')), Dropdown::make('二')->action(Action::make('sync', '同步')))],
    'twice in one dropdown' => [fn (Grid $grid) => $grid->tools(Dropdown::make('一')->action(Action::make('sync', '同步'))->action(Action::make('sync', '同步')))],
]);

it('keeps the 3a rule for a static toolbar modal and emits lazyUrl for a lazy one', function () {
    toolbarItems();
    $grid = function () {
        $inner = Grid::make(CellItem::query())->title('內層');
        $inner->column('customer');

        return $inner;
    };

    expect(toolbarError(fn (Grid $g) => $g->tools(Modal::make('開', '表單')->body(Form::make(CellItem::class)->submitTo('post', '/x')))))->toContain('DialogForm');

    expect(toolbarError(fn (Grid $g) => $g->tools(Modal::make('開', '列表')->body(Card::make('c', $grid())))))->toContain('Grid');
});

it('emits lazyUrl for a lazy toolbar modal', function () {
    $envelope = toolbarEnvelope(fn (Grid $grid) => $grid->tools(Modal::make('說明', '匯入格式')->lazy('/admin/fragments/help')->size('lg')));

    expect($envelope['page']['toolbar'])->toBe([
        ['type' => 'modal', 'trigger' => ['label' => '說明'], 'title' => '匯入格式', 'size' => 'lg', 'lazyUrl' => '/admin/fragments/help'],
    ])
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([])
        ->and(ListRules::errors($envelope['page']))->toBe([]);
});

it('refuses a Closure URL on a toolbar tool, saying only row actions take one', function (Closure $tool) {
    expect(toolbarError(fn (Grid $grid) => $grid->tools($tool())))->toContain('工具列表')->toContain('rowActions()');
})->with([
    'Button' => [fn () => Button::make('看', fn (Model $row) => '/x')],
    'Modal::lazy' => [fn () => Modal::make('看', '標題')->lazy(fn (Model $row) => '/x')],
    'DialogForm' => [fn () => DialogForm::make('改', fn (Model $row) => '/x')],
    'DialogTable' => [fn () => DialogTable::make('紀錄', '標題', fn (Model $row) => '/x')],
]);

it('refuses a Closure URL on a page or card tool, saying only row actions take one', function (Closure $tool) {
    $request = Request::create('/');

    expect(thrownMessage(fn () => Page::make('P')->body($tool())->toSchema($request), LogicException::class))->toContain('rowActions()')
        ->and(thrownMessage(fn () => Page::make('P')->body(Card::make('c')->tools($tool()))->toSchema($request), LogicException::class))->toContain('rowActions()');
})->with([
    'Button' => [fn () => Button::make('看', fn (Model $row) => '/x')],
    'Modal::lazy' => [fn () => Modal::make('看', '標題')->lazy(fn (Model $row) => '/x')],
    'DialogForm' => [fn () => DialogForm::make('改', fn (Model $row) => '/x')],
    'DialogTable' => [fn () => DialogTable::make('紀錄', '標題', fn (Model $row) => '/x')],
]);

it('refuses a dropdown with an action outside a grid toolbar', function () {
    $request = Request::create('/');
    $dropdown = fn () => Dropdown::make('更多')->link('a', '/a')->action(Action::make('sync', '同步'));

    expect(thrownMessage(fn () => Page::make('P')->body($dropdown())->toSchema($request), LogicException::class))->toContain('更多')->toContain('tools()')
        ->and(thrownMessage(fn () => Page::make('P')->body(Card::make('c')->tools($dropdown()))->toSchema($request), LogicException::class))->toContain('更多')->toContain('tools()');
});

it('shares the page context with an embedded grid, so a toolbar modal tabs key clashes with the page', function () {
    $grid = function () {
        $grid = Grid::make(ActionItem::query())->title('工具列表');
        $grid->column('name');

        return $grid->tools(Modal::make('說明', '說明')->body(Tabs::make('info')->tab('b', 'B', Text::make('y'))));
    };
    $tabs = fn () => Tabs::make('info')->tab('a', 'A', Text::make('x'));
    $request = Request::create('/');

    expect(thrownMessage(fn () => Page::make('P')->body($tabs(), $grid())->toSchema($request)))->toContain('info')
        ->and(thrownMessage(fn () => Page::make('P')->body($grid(), $tabs())->toSchema($request)))->toContain('info');

    $page = Page::make('P')->body($grid())->toSchema($request);

    expect($page['grid']['toolbar'][0]['children'][0]['key'])->toBe('info')
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope'))->toBe([])
        ->and(ListRules::errors($page['grid']))->toBe([]);
});

it('checks the tabs keys of a list page toolbar within the grid', function () {
    $tabs = fn (string $tab) => Modal::make('說明', '說明')->body(Tabs::make('info')->tab($tab, 'T', Text::make('x')));

    expect(toolbarError(fn (Grid $grid) => $grid->tools($tabs('a'), $tabs('b'))))->toContain('info');
});

it('emits icon on a button, on a page and in a toolbar', function () {
    $node = Button::make('新增', '/admin/x/create')->icon('plus')->toNode(new PageContext(Request::create('/')));
    $envelope = toolbarEnvelope(fn (Grid $grid) => $grid->tools(Button::make('新增', '/admin/x/create')->icon('plus')->newTab()->tooltip('開新分頁')));

    expect($node)->toBe(['type' => 'button', 'label' => '新增', 'href' => '/admin/x/create', 'icon' => 'plus'])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => ['type' => 'page', 'title' => 'T', 'body' => [$node]]], 'PageEnvelope'))->toBe([])
        ->and($envelope['page']['toolbar'])->toBe([['type' => 'button', 'label' => '新增', 'href' => '/admin/x/create', 'newTab' => true, 'tooltip' => '開新分頁', 'icon' => 'plus']])
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
});

it('renders a widget-only toolbar on Route::get, and leaves the action references out with the actions there', function () {
    app()->detectEnvironment(fn () => 'production');
    Log::spy();
    $grid = Grid::make(ActionItem::query())->title('工具列表 on Route::get');
    $grid->column('name');
    $grid->tools(
        Button::make('新增', '/admin/x/create'),
        Dropdown::make('更多')->link('a', '/a')->action(Action::make('sync', '同步')),
        Action::make('export-all', '全部匯出'),
    );

    $page = $grid->toSchema(Request::create('/admin/x'));

    expect($page['actions']['tools'])->toBe([])
        ->and($page['toolbar'])->toBe([
            ['type' => 'button', 'label' => '新增', 'href' => '/admin/x/create'],
            ['type' => 'dropdown', 'trigger' => ['label' => '更多'], 'items' => [['type' => 'link', 'label' => 'a', 'href' => '/a']]],
        ])
        ->and(ListRules::errors($page))->toBe([])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope'))->toBe([]);

    $plain = Grid::make(ActionItem::query())->title('只有連結');
    $plain->column('name');
    $plain->tools(Button::make('新增', '/admin/x/create'));

    app()->detectEnvironment(fn () => 'local');
    expect($plain->toSchema(Request::create('/admin/x'))['toolbar'])->toHaveCount(1);
});

it('leaves no stray divider and no empty dropdown once the action items are left out', function () {
    app()->detectEnvironment(fn () => 'production');
    Log::spy();
    $action = fn (string $key) => Action::make($key, $key);
    $grid = Grid::make(ActionItem::query())->title('工具列表 on Route::get');
    $grid->column('name');
    $grid->tools(
        Dropdown::make('開頭')->action($action('a1'))->divider()->link('a', '/a'),
        Dropdown::make('結尾')->link('b', '/b')->divider()->action($action('b1')),
        Dropdown::make('中間')->link('c', '/c')->divider()->action($action('c1'))->divider()->link('d', '/d'),
        Dropdown::make('只有操作')->action($action('e1'))->divider()->action($action('e2')),
    );

    $page = $grid->toSchema(Request::create('/admin/x'));
    $link = fn (string $label) => ['type' => 'link', 'label' => $label, 'href' => '/'.$label];

    expect($page['toolbar'])->toBe([
        ['type' => 'dropdown', 'trigger' => ['label' => '開頭'], 'items' => [$link('a')]],
        ['type' => 'dropdown', 'trigger' => ['label' => '結尾'], 'items' => [$link('b')]],
        ['type' => 'dropdown', 'trigger' => ['label' => '中間'], 'items' => [$link('c'), ['type' => 'divider'], $link('d')]],
    ])
        ->and(ListRules::errors($page))->toBe([])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope'))->toBe([]);

    // A toolbar of action-only dropdowns: nothing is left, so no toolbar is sent.
    $bare = Grid::make(ActionItem::query())->title('只有操作');
    $bare->column('name');
    $bare->tools(Dropdown::make('更多')->action($action('x1')));

    expect($bare->toSchema(Request::create('/admin/x')))->not->toHaveKey('toolbar');
});
