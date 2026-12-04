<?php

use Brume\Grid\Actions\Action;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Grid\GridRouteRegistrar;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\User;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Brume\Tests\Support\Models\SortItem;
use Brume\Tests\Support\Models\TreeNode;
use Brume\Widgets\Alert;
use Brume\Widgets\Card;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** Routes under /admin behind Brume's middleware and brume.auth, as a project's routes/brume.php is loaded. */
function pageRoutes(Closure $routes): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group($routes);
    Route::getRoutes()->refreshNameLookups();
}

/** A grid over the cell items of shop 1 that declares every endpoint feature except ordering. */
function featureGrid(string $title = 'Items'): Grid
{
    $grid = Grid::make(CellItem::query()->where('shop_id', 1))->title($title);
    $grid->column('customer', '客戶')->editable(Editor::text());
    $grid->column('status', '狀態');
    $grid->rowActions(Action::make('close', '結案')->handle(function (Collection $models) {
        $models->each->update(['status' => 'done']);
    }));
    $grid->exportable('items');
    $grid->filters()->equal('customer', '客戶')->remoteSelect(User::class, 'name', searchColumns: ['name', 'username']);
    $grid->quickCreate(function ($form) {
        $form->text('customer')->required();
        $form->number('shop_id')->default(1);
    });
    $grid->editUrl(fn ($row) => '/admin/items/'.$row->id.'/edit');

    return $grid;
}

function featurePage(?Grid $grid = null): Page
{
    return Page::make('Items')->description('Grid with company')
        ->row(function (Row $row) use ($grid) {
            $row->column(8, Card::make('List', $grid ?? featureGrid())->flush());
            $row->column(4, Alert::make('side note'));
        });
}

beforeEach(fn () => $this->actingAs(brumeUser(), 'brume'));

it('registers the page route and the seven endpoints like brumeGrid does', function () {
    $route = null;
    pageRoutes(function () use (&$route) {
        $route = Route::brumePage('items', fn () => featurePage())->name('brume.items.index');
        Route::brumeGrid('plain', fn () => featureGrid());
    });
    $uris = fn (string $prefix) => collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), "admin/{$prefix}"))
        ->map(fn ($r) => implode('|', array_diff($r->methods(), ['HEAD'])).' '.str_replace("admin/{$prefix}", '', $r->uri()))
        ->sort()->values()->all();

    expect($route)->toBeInstanceOf(GridRouteRegistrar::class)
        ->and($uris('items'))->toBe($uris('plain'))
        ->and($uris('items'))->toHaveCount(8)
        ->and($route->page()->getName())->toBe('brume.items.index')
        ->and($route->page()->getAction('brume_grid'))->toBe('page');
    foreach ($route->endpoints() as $name => $endpoint) {
        expect($endpoint->getAction('brume_grid'))->toBe($name);
    }
});

it('renders the page with the grid schema, endpoints included, validated against v0', function () {
    CellItem::query()->create(['shop_id' => 1, 'customer' => 'Ada']);
    pageRoutes(fn () => Route::brumePage('items', fn () => featurePage())->name('brume.items.index'));

    $envelope = $this->get('/admin/items?sort=customer')->assertOk()->assertInertia(fn ($page) => $page
        ->component('brume/page')
        ->where('envelope.page.type', 'page')
        ->where('envelope.page.grid.endpoints.action', '/admin/items/_brume/actions/{action}')
        ->where('envelope.page.grid.endpoints.cell', '/admin/items/_brume/cells/{id}')
        ->where('envelope.page.grid.endpoints.options', '/admin/items/_brume/options/{source}')
        ->where('envelope.page.grid.export.url', '/admin/items/_brume/export')
        ->where('envelope.page.grid.gridId', 'brume.items.index')
        ->where('envelope.page.grid.rows.0.customer', 'Ada')
        ->has('envelope.page.grid.quickCreate')
        ->missing('envelope.page.grid.type'))->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
});

it('answers every endpoint through the embedded grid', function () {
    $ada = CellItem::query()->create(['shop_id' => 1, 'customer' => 'Ada', 'status' => 'open']);
    pageRoutes(fn () => Route::brumePage('items', fn () => featurePage()));

    // action
    $action = $this->postJson('/admin/items/_brume/actions/close', ['target' => 'row', 'ids' => [$ada->id]])->assertOk();
    expect(JsonSchema::errors($action->json(), 'ActionResponse'))->toBe([])->and($ada->fresh()->status)->toBe('done');

    // cell
    $this->patchJson("/admin/items/_brume/cells/{$ada->id}", ['column' => 'customer', 'value' => 'Zed'])->assertOk();
    expect($ada->fresh()->customer)->toBe('Zed');

    // export
    $export = $this->get('/admin/items/_brume/export')->assertOk();
    expect($export->headers->get('content-disposition'))->toContain('items');

    // options
    User::query()->create(['username' => 'zed1', 'password' => 'x', 'name' => 'Zed One']);
    $options = $this->getJson('/admin/items/_brume/options/customer?q=Zed')->assertOk();
    expect(array_column($options->json('data'), 'label'))->toBe(['Zed One']);

    // quick-create
    $created = $this->postJson('/admin/items/_brume/quick-create', ['values' => ['customer' => 'Quick', 'shop_id' => 1]])->assertOk();
    expect(CellItem::query()->where('customer', 'Quick')->exists())->toBeTrue()
        ->and($created->json('id'))->not->toBeNull();
    $this->postJson('/admin/items/_brume/quick-create', ['values' => (object) []])->assertUnprocessable()->assertJsonValidationErrors('customer');

    // reorder (not declared on this grid: the Grid's own JSON 404, as on brumeGrid)
    $this->getJson('/admin/items/_brume/reorder')->assertNotFound()->assertJsonStructure(['message']);
    $this->postJson('/admin/items/_brume/reorder', ['ids' => []])->assertNotFound();
});

it('answers the same as a brumeGrid route for the same grid', function (string $method, string $suffix, array $body) {
    CellItem::query()->create(['shop_id' => 1, 'customer' => 'Ada']);
    User::query()->create(['username' => 'zed1', 'password' => 'x', 'name' => 'Zed One']);
    pageRoutes(function () {
        Route::brumePage('embedded', fn () => featurePage());
        Route::brumeGrid('plain', fn () => featureGrid());
    });

    $plain = $this->json($method, "/admin/plain/_brume/{$suffix}", $body);
    $embedded = $this->json($method, "/admin/embedded/_brume/{$suffix}", $body);

    expect($embedded->getStatusCode())->toBe($plain->getStatusCode())
        ->and($embedded->headers->get('content-type'))->toBe($plain->headers->get('content-type'));
    if ($plain->headers->get('content-type') === 'application/json') {
        expect($embedded->json())->toBe($plain->json());
    }
})->with([
    'options' => ['GET', 'options/customer?q=Zed', []],
    'options unknown source' => ['GET', 'options/nope', []],
    'export' => ['GET', 'export', []],
    'reorder items (undeclared)' => ['GET', 'reorder', []],
    'action unknown' => ['POST', 'actions/missing', ['target' => 'row', 'ids' => [1]]],
]);

it('answers the reorder endpoints of an orderable grid on the page', function () {
    $a = SortItem::query()->create(['shop_id' => 1, 'name' => 'A', 'sort' => 1]);
    $b = SortItem::query()->create(['shop_id' => 1, 'name' => 'B', 'sort' => 2]);
    $c = SortItem::query()->create(['shop_id' => 1, 'name' => 'C', 'sort' => 3]);
    pageRoutes(fn () => Route::brumePage('sorts', function () {
        $grid = Grid::make(SortItem::query()->where('shop_id', 1))->title('Sorts');
        $grid->column('name')->primary();
        $grid->orderable('sort');

        return Page::make('Sorts')->body(Card::make('Order', $grid));
    }));

    $envelope = $this->get('/admin/sorts')->assertOk()->viewData('page')['props']['envelope'];
    expect($envelope['page']['grid']['ordering'])->toBe(['mode' => 'list', 'column' => 'sort', 'direction' => 'asc'])
        ->and($envelope['page']['grid']['endpoints']['reorder'])->toBe('/admin/sorts/_brume/reorder')
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);

    expect(array_column($this->getJson('/admin/sorts/_brume/reorder')->assertOk()->json('items'), 'label'))->toBe(['A', 'B', 'C']);
    $this->postJson('/admin/sorts/_brume/reorder', ['id' => $a->id, 'after' => $c->id])->assertOk();
    expect(SortItem::query()->where('shop_id', 1)->orderBy('sort')->pluck('name')->all())->toBe(['B', 'C', 'A']);
    expect($b->fresh()->sort)->toBeLessThan($c->fresh()->sort);
});

it('answers the reorder endpoints of a tree view grid on the page', function () {
    $a = TreeNode::query()->create(['shop_id' => 1, 'name' => 'A', 'parent_id' => null, 'order' => 1]);
    $b = TreeNode::query()->create(['shop_id' => 1, 'name' => 'B', 'parent_id' => null, 'order' => 2]);
    pageRoutes(fn () => Route::brumePage('tree', function () {
        $grid = Grid::make(TreeNode::query()->where('shop_id', 1))->title('Tree');
        $grid->column('name')->primary();
        $grid->treeView();

        return Page::make('Tree')->body($grid);
    }));

    $envelope = $this->get('/admin/tree')->assertOk()->viewData('page')['props']['envelope'];
    expect($envelope['page']['grid']['ordering'])->toBe(['mode' => 'tree', 'column' => 'order', 'direction' => 'asc'])
        ->and(array_column($envelope['page']['grid']['rows'], 'name'))->toBe(['A', 'B'])
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);

    $this->getJson('/admin/tree/_brume/reorder')->assertNotFound();
    $this->postJson('/admin/tree/_brume/reorder', ['id' => $b->id, 'parent' => $a->id])->assertOk();
    expect($b->fresh()->parent_id)->toBe($a->id);
});

it('keeps the grid in a content tab on the page and answers its endpoints', function () {
    $ada = CellItem::query()->create(['shop_id' => 1, 'customer' => 'Ada']);
    pageRoutes(fn () => Route::brumePage('tabbed', fn () => Page::make('T')->body(
        Tabs::make('tabs')->tab('first', 'First', Text::make('x'))->tab('second', 'Second', featureGrid('Tabbed')),
    )));

    $this->get('/admin/tabbed?page=1')->assertOk()->assertInertia(fn ($page) => $page
        ->where('envelope.page.body.0.columns.0.children.0.tabs.1.children.0.type', 'grid')
        ->where('envelope.page.grid.endpoints.cell', '/admin/tabbed/_brume/cells/{id}'));
    $this->patchJson("/admin/tabbed/_brume/cells/{$ada->id}", ['column' => 'customer', 'value' => 'Zed'])->assertOk();
    expect($ada->fresh()->customer)->toBe('Zed');
});

it('answers every endpoint of a page without a grid with a JSON 404, and the page itself normally', function (string $method, string $suffix) {
    pageRoutes(fn () => Route::brumePage('plainpage', fn () => Page::make('No grid')->body(Alert::make('hi'))));

    $this->get('/admin/plainpage')->assertOk()->assertInertia(fn ($page) => $page->where('envelope.page.title', 'No grid')->missing('envelope.page.grid'));
    $this->json($method, "/admin/plainpage/_brume/{$suffix}", ['target' => 'row', 'ids' => [1]])->assertNotFound()->assertJsonStructure(['message']);
})->with([
    'quick-create' => ['POST', 'quick-create'],
    'action' => ['POST', 'actions/close'],
    'cell' => ['PATCH', 'cells/1'],
    'export' => ['GET', 'export'],
    'options' => ['GET', 'options/customer'],
    'reorder items' => ['GET', 'reorder'],
    'reorder' => ['POST', 'reorder'],
]);

it('keeps the endpoints behind brume.auth and the page route middleware', function () {
    pageRoutes(fn () => Route::brumePage('guarded', fn () => featurePage())->middleware('can:manage'));
    Gate::define('manage', fn () => false);

    $this->getJson('/admin/guarded/_brume/export')->assertForbidden();
    $this->get('/admin/guarded')->assertForbidden();
});

it('still fails loudly when the action returns neither a Grid nor a Page', function () {
    $this->withoutExceptionHandling();
    pageRoutes(fn () => Route::brumePage('broken', fn () => response()->json(['ok' => true])));

    $this->getJson('/admin/broken/_brume/export');
})->throws(LogicException::class, '必須回傳 Grid');

it('routes a Grid returned straight to brumePage like brumeGrid', function () {
    CellItem::query()->create(['shop_id' => 1, 'customer' => 'Ada']);
    pageRoutes(fn () => Route::brumePage('straight', fn () => featureGrid('Straight')));

    $this->get('/admin/straight')->assertOk()->assertInertia(fn ($page) => $page->where('envelope.page.type', 'list'));
    $this->getJson('/admin/straight/_brume/options/customer')->assertOk();
});

// A Page with a Grid on a plain Route::get: whatever a Grid does today on a plain route.

it('throws in local when a grid needing endpoints sits in a page on Route::get', function () {
    $this->withoutExceptionHandling();
    app()->detectEnvironment(fn () => 'local');
    Route::middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->get('/plain-get-local', fn () => featurePage(featureGrid('Plain local')));

    expect(thrownMessage(fn () => $this->get('/plain-get-local'), LogicException::class))->toContain('Route::brumeGrid')->toContain('Plain local');
});

it('logs once and leaves endpoint features out when a page on Route::get holds such a grid outside local', function () {
    Log::spy();
    Route::middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->get('/plain-get-prod', fn () => featurePage(featureGrid('Plain prod')));

    $first = $this->get('/plain-get-prod')->assertOk()->viewData('page')['props']['envelope'];
    $this->get('/plain-get-prod')->assertOk();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'Plain prod') && str_contains($message, 'Route::brumeGrid'));
    expect($first['page']['grid'])->not->toHaveKeys(['endpoints', 'export', 'quickCreate'])
        ->and($first['page']['grid']['actions']['row'])->toBe([])
        ->and(JsonSchema::errors($first, 'PageEnvelope'))->toBe([]);
});

it('renders a page on Route::get whose grid declares no endpoint feature', function () {
    Route::middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->get('/plain-get-simple', function () {
        $grid = Grid::make(CellItem::class)->title('Simple');
        $grid->column('customer');

        return Page::make('P')->body($grid);
    });

    $this->get('/plain-get-simple')->assertOk()->assertInertia(fn ($page) => $page->where('envelope.page.grid.title', 'Simple')->missing('envelope.page.grid.endpoints'));
});

it('refuses a second grid on a real page, in a column and in a card', function () {
    $request = request();

    expect(thrownMessage(fn () => Page::make('P')->row(function (Row $row) {
        $row->column(6, featureGrid('One'));
        $row->column(6, featureGrid('Two'));
    })->toSchema($request)))->toContain('最多只能有一個 Grid')
        ->and(thrownMessage(fn () => Page::make('P')->body(featureGrid('One'), Card::make('c', featureGrid('Two')))->toSchema($request)))->toContain('最多只能有一個 Grid');
});
