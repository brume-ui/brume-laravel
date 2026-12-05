<?php

use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\TreeNode;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Order;

/**
 * /admin/layout: five order columns (number, customer, amount, status, category; category hidden by
 * default) on a Route::brumeGrid page; $declare configures the grid.
 */
function layoutRoutes(?Closure $declare = null): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('layout', function () use ($declare) {
            $grid = Grid::make(Order::query())->title('訂單');
            $grid->column('number', '編號')->hidden();
            $grid->column('customer', '客戶');
            $grid->column('amount', '金額')->numeric();
            $grid->column('status', '狀態');
            $grid->column('category', '分類');
            $declare?->__invoke($grid);

            return $grid;
        }));
}

/**
 * @return array<string, mixed> the whole envelope, for validating against the schema
 */
function layoutEnvelope(): array
{
    return test()->get('/admin/layout')->assertOk()->viewData('page')['props']['envelope'];
}

function layoutPage(): array
{
    return layoutEnvelope()['page'];
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
});

it('emits neither fixed nor columnGroups without the two methods', function () {
    layoutRoutes();
    $page = layoutPage();

    expect($page)->not->toHaveKey('columnGroups')
        ->and(collect($page['columns'])->contains(fn ($c) => array_key_exists('fixed', $c)))->toBeFalse();
});

it('fixes the first and last declared columns, a hidden one included', function () {
    layoutRoutes(fn (Grid $grid) => $grid->fixColumns(2, 1));
    $envelope = layoutEnvelope();
    $columns = $envelope['page']['columns'];

    expect(array_map(fn ($c) => $c['fixed'] ?? null, $columns))->toBe(['left', 'left', null, null, 'right'])
        ->and($columns[2])->not->toHaveKey('fixed')
        ->and($columns[0]['hiddenByDefault'])->toBeTrue()
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
});

it('fixes only the right side', function () {
    layoutRoutes(fn (Grid $grid) => $grid->fixColumns(0, 2));

    expect(array_map(fn ($c) => $c['fixed'] ?? null, layoutPage()['columns']))->toBe([null, null, null, 'right', 'right']);
});

it('refuses fixColumns that overlap or are negative, naming the grid', function (int $left, int $right) {
    layoutRoutes(fn (Grid $grid) => $grid->fixColumns($left, $right));

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/layout'))->toThrow(LogicException::class, '「訂單」');
})->with(['overlap' => [3, 3], 'too many' => [6, 0], 'negative left' => [-1, 0], 'negative right' => [1, -1]]);

it('groups adjacent columns under one header, in column order', function () {
    layoutRoutes(fn (Grid $grid) => $grid->combine('交易', ['status', 'amount', 'customer']));
    $envelope = layoutEnvelope();

    expect($envelope['page']['columnGroups'])->toBe([['label' => '交易', 'keys' => ['customer', 'amount', 'status']]])
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
});

it('orders the groups by their first column, and may be called before the columns exist', function () {
    $grid = Grid::make(Order::query())->title('訂單');
    $grid->combine('後', ['status', 'category'])->combine('前', ['number', 'customer']);
    foreach (['number', 'customer', 'amount', 'status', 'category'] as $key) {
        $grid->column($key);
    }
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('layout', fn () => $grid));

    expect(array_column(layoutPage()['columnGroups'], 'label'))->toBe(['前', '後']);
});

it('allows groups inside the fixed side and outside it', function () {
    layoutRoutes(function (Grid $grid) {
        $grid->fixColumns(2, 1)->combine('左', ['number', 'customer'])->combine('中', ['amount', 'status']);
    });
    $envelope = layoutEnvelope();

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([])
        ->and(count($envelope['page']['columnGroups']))->toBe(2);
});

it('refuses a bad combine(), naming the grid and the key', function (array $groups, string $needle) {
    layoutRoutes(function (Grid $grid) use ($groups) {
        foreach ($groups as $label => $keys) {
            $grid->combine($label, $keys);
        }
    });

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/layout'))->toThrow(LogicException::class, $needle);
})->with([
    'unknown key' => [['金額' => ['amount', 'nope']], '「nope」'],
    'key in two groups' => [['甲' => ['amount', 'status'], '乙' => ['status', 'category']], '「status」'],
    'key twice in one group' => [['甲' => ['amount', 'amount']], '「amount」'],
    'not adjacent' => [['甲' => ['number', 'amount']], '「甲」'],
    'empty' => [['甲' => []], '「甲」'],
]);

it('refuses a group straddling the fixed boundary, naming the grid', function () {
    layoutRoutes(fn (Grid $grid) => $grid->fixColumns(2)->combine('跨', ['customer', 'amount']));

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/layout'))->toThrow(LogicException::class, '「訂單」');
});

it('refuses a group straddling the right fixed boundary, naming the grid, the group and the column', function () {
    // status and category are fixed on the right; amount is not.
    layoutRoutes(fn (Grid $grid) => $grid->fixColumns(0, 2)->combine('跨右', ['amount', 'status']));

    $this->withoutExceptionHandling();

    expect(thrownMessage(fn () => $this->get('/admin/layout'), LogicException::class))
        ->toContain('「訂單」')->toContain('「跨右」')->toContain('跨過了固定欄位的邊界')->toContain('欄位「status」');
});

it('refuses fixColumns() or combine() on a treeView() grid, in either order', function (bool $treeFirst, string $method) {
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('tree', function () use ($treeFirst, $method) {
            $grid = Grid::make(TreeNode::query()->where('shop_id', 1))->title('節點');
            $grid->column('name', '名稱')->primary();
            $apply = fn () => $method === 'fix' ? $grid->fixColumns(1) : $grid->combine('群', ['name']);
            if ($treeFirst) {
                $grid->treeView();
                $apply();
            } else {
                $apply();
                $grid->treeView();
            }

            return $grid;
        }));

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/tree'))->toThrow(LogicException::class, '「節點」');
})->with([[true, 'fix'], [false, 'fix'], [true, 'combine'], [false, 'combine']]);

it('allows orderable() together with the layout', function () {
    layoutRoutes(function (Grid $grid) {
        $grid->orderable('id')->fixColumns(1)->combine('交易', ['amount', 'status']);
    });

    expect(JsonSchema::errors(layoutEnvelope(), 'PageEnvelope'))->toBe([]);
});
