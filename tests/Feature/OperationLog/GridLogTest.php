<?php

use Brume\BrumeManager;
use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\OperationLog;
use Brume\OperationLog\Masker;
use Brume\OperationLog\OperationLogger;
use Brume\Permissions\Catalog;
use Brume\Tests\Support\Models\ActionItem;
use Brume\Tests\Support\Models\SortItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use OpenSpout\Reader\XLSX\Reader;
use Workbench\App\Http\Controllers\OrderController;
use Workbench\App\Http\Controllers\ProductCategoryTreeController;
use Workbench\App\Models\Order;
use Workbench\App\Models\ProductCategory;

/** /admin/log-items: shop 1's soft-deletable items on a Route::brumeGrid page; $declare adds what the test needs. */
function oplogItemRoutes(Closure $declare): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('log-items', function () use ($declare) {
            $grid = Grid::make(ActionItem::query()->where('shop_id', 1))->title('Items');
            $grid->column('name')->primary();
            $declare($grid);

            return $grid;
        }));
}

/** /admin/log-sorts: shop 1's items, orderable by `sort`. */
function oplogSortRoutes(): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeGrid('log-sorts', function () {
            $grid = Grid::make(SortItem::query()->where('shop_id', 1))->title('Sorts');
            $grid->column('name')->primary();
            $grid->orderable('sort');

            return $grid;
        }));
}

/** @return list<list<mixed>> the rows of the streamed .xlsx */
function oplogSheet(string $content): array
{
    $path = tempnam(sys_get_temp_dir(), 'brume-oplog-');
    file_put_contents($path, $content);
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }
    $reader->close();
    unlink($path);

    return $rows;
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    // The workbench 訂單 and 分類排序 resources (their routes are only loaded by the dev server).
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])->group(function () {
        Route::brumeResource('orders', OrderController::class)->names('brume.orders');
        Route::brumeResource('product-category-tree', ProductCategoryTreeController::class)->names('brume.product-category-tree');
    });
});

afterEach(function () {
    ActionItem::flushEventListeners();
});

it('logs a row delete and a batch delete', function () {
    [$a, $b, $c] = Order::factory()->count(3)->create()->all();

    $this->postJson('/admin/orders/_brume/actions/delete', ['target' => 'row', 'ids' => [$a->id]])->assertOk();
    $this->postJson('/admin/orders/_brume/actions/delete', ['target' => 'batch', 'ids' => [$b->id, $c->id]])->assertOk();

    [$row, $batch] = OperationLog::query()->orderBy('id')->get()->all();
    expect($row->event)->toBe('delete')
        ->and($row->record_key)->toBe((string) $a->id)
        ->and($row->resource)->toBe('orders')
        ->and($row->permission)->toBe('orders.delete')
        ->and($row->changes)->toBeNull()
        ->and($batch->event)->toBe('delete')
        ->and($batch->record_key)->toBe("{$b->id},{$c->id}");
});

it('records only rows really deleted', function () {
    $items = collect(['A', 'B', 'C'])->map(fn (string $name) => ActionItem::query()->create(['shop_id' => 1, 'name' => $name]));
    ActionItem::deleting(fn (ActionItem $item) => $item->name !== 'B');
    oplogItemRoutes(fn (Grid $grid) => $grid->deletable());

    $this->postJson('/admin/log-items/_brume/actions/delete', ['target' => 'batch', 'ids' => $items->pluck('id')->all()])->assertOk();
    $this->postJson('/admin/log-items/_brume/actions/delete', ['target' => 'row', 'ids' => [$items[1]->id]])->assertOk();

    // A and C are soft deleted (still in the table, trashed); B's listener kept it, and the second call deleted nothing.
    expect(ActionItem::withTrashed()->count())->toBe(3)
        ->and(OperationLog::query()->pluck('record_key')->all())->toBe(["{$items[0]->id},{$items[2]->id}"]);
});

it('logs a custom action with its permission and input', function () {
    $order = Order::factory()->create(['status' => 'paid']);

    $this->postJson('/admin/orders/_brume/actions/refund', ['target' => 'row', 'ids' => [$order->id]])->assertOk();

    $refund = OperationLog::query()->sole();
    expect($refund->event)->toBe('action')
        ->and($refund->record_key)->toBe((string) $order->id)
        ->and($refund->resource)->toBe('orders')
        ->and($refund->permission)->toBe('orders.refund')
        ->and($refund->changes)->toEqual(['action' => 'refund']);

    $item = ActionItem::query()->create(['shop_id' => 1, 'name' => 'A']);
    oplogItemRoutes(fn (Grid $grid) => $grid->rowActions(
        Action::make('connect', '連線')
            ->form(function (Form $form) {
                $form->text('host', '主機');
                $form->text('api_token', 'Token');
            })
            ->handle(fn () => Feedback::toast('warning', '只是提醒')),
    ));

    $this->postJson('/admin/log-items/_brume/actions/connect', ['target' => 'row', 'ids' => [$item->id], 'input' => ['host' => 'shop.test', 'api_token' => 'clear-action-token']])
        ->assertOk();

    $connect = OperationLog::query()->orderByDesc('id')->first();
    expect($connect->event)->toBe('action')
        ->and($connect->record_key)->toBe((string) $item->id)
        ->and($connect->changes)->toEqual(['action' => 'connect', 'input' => ['host' => 'shop.test', 'api_token' => '***']])
        ->and(DB::table('brume_operation_logs')->where('changes', 'like', '%clear-action-token%')->count())->toBe(0);
});

it('masks a password input of an action by its type', function () {
    $item = ActionItem::query()->create(['shop_id' => 1, 'name' => 'A']);
    oplogItemRoutes(fn (Grid $grid) => $grid->rowActions(
        Action::make('unlock', '解鎖')
            ->form(function (Form $form) {
                $form->text('reason', '原因');
                $form->password('pin', 'PIN');
            })
            ->handle(fn () => null),
    ));

    $this->postJson('/admin/log-items/_brume/actions/unlock', ['target' => 'row', 'ids' => [$item->id], 'input' => ['reason' => '忘記', 'pin' => 'clear-action-pin']])
        ->assertOk();

    expect(OperationLog::query()->sole()->changes)->toEqual(['action' => 'unlock', 'input' => ['reason' => '忘記', 'pin' => '***']])
        ->and(DB::table('brume_operation_logs')->where('changes', 'like', '%clear-action-pin%')->count())->toBe(0);
});

it('logs a tool action with no record key', function () {
    oplogItemRoutes(fn (Grid $grid) => $grid->tools(Action::make('sync', '同步')->handle(fn () => null)));

    $this->postJson('/admin/log-items/_brume/actions/sync', ['target' => 'tool', 'ids' => []])->assertOk();

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('action')
        ->and($log->record_key)->toBeNull()
        ->and($log->changes)->toEqual(['action' => 'sync']);
});

it('logs a cell edit with old and new', function () {
    $order = Order::factory()->create(['status' => 'pending']);

    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'paid'])->assertOk();
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'paid'])->assertOk();

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('cell')
        ->and($log->record_key)->toBe((string) $order->id)
        ->and($log->resource)->toBe('orders')
        ->and($log->permission)->toBe('orders.update')
        ->and($log->changes)->toEqual(['status' => ['old' => 'pending', 'new' => 'paid']]);
});

it('does not log a refused cell edit', function () {
    $order = Order::factory()->create(['status' => 'pending']);

    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'nope'])->assertUnprocessable();
    $this->actingAs(brumeUserWith(['orders.view']), 'brume');
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'paid'])->assertForbidden();

    expect($order->fresh()->status)->toBe('pending')
        ->and(OperationLog::query()->count())->toBe(0);
});

it('logs a tree move and a list reorder', function () {
    $first = ProductCategory::query()->create(['name' => '甲', 'parent_id' => null, 'position' => 1]);
    $second = ProductCategory::query()->create(['name' => '乙', 'parent_id' => null, 'position' => 2]);
    $items = collect(['A', 'B'])->map(fn (string $name, int $i) => SortItem::query()->create(['shop_id' => 1, 'name' => $name, 'sort' => $i + 1]));
    oplogSortRoutes();

    $this->postJson('/admin/product-category-tree/_brume/reorder', ['id' => $second->id, 'parent' => null, 'before' => $first->id])->assertOk();
    $this->postJson('/admin/log-sorts/_brume/reorder', ['ids' => [$items[1]->id, $items[0]->id]])->assertOk();

    [$move, $list] = OperationLog::query()->orderBy('id')->get()->all();
    expect($move->event)->toBe('reorder')
        ->and($move->record_key)->toBe((string) $second->id)
        ->and($move->resource)->toBe('product-category-tree')
        ->and($move->permission)->toBe('product-category-tree.update')
        ->and($move->changes)->toBeNull()
        ->and($list->event)->toBe('reorder')
        ->and($list->record_key)->toBeNull();
});

it('logs an export with scope, filters and count', function () {
    Order::factory()->count(3)->create(['status' => 'paid']);
    Order::factory()->count(2)->create(['status' => 'pending']);

    $content = $this->get('/admin/orders/_brume/export?export_scope=all&filter[status]=paid&q=')->assertOk()->streamedContent();

    $rows = oplogSheet($content);
    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('export')
        ->and($log->record_key)->toBeNull()
        ->and($log->resource)->toBe('orders')
        ->and($log->permission)->toBe('orders.export')
        ->and($log->changes)->toEqual([
            'scope' => 'all',
            'filters' => [['key' => 'status', 'label' => '狀態', 'display' => '已付款']],
            'count' => count($rows) - 1,
        ])
        ->and(count($rows) - 1)->toBe(3);

    $this->get('/admin/orders/_brume/export?export_scope=page&q=nothing-matches')->assertOk()->streamedContent();

    expect(OperationLog::query()->orderByDesc('id')->first()->changes)
        ->toEqual(['scope' => 'page', 'filters' => [], 'search' => 'nothing-matches', 'count' => 0]);
});

it('does not log page views or option lookups', function () {
    $order = Order::factory()->create();

    $this->get('/admin/orders')->assertOk();
    $this->getJson("/admin/orders/{$order->id}/edit", ['X-Brume-Form' => '1'])->assertOk();
    $this->getJson('/admin/orders/_brume/options/customer')->assertOk();

    expect(OperationLog::query()->count())->toBe(0);
});

it('runs the action when the table is missing', function () {
    withoutOperationLogTable(function () {
        Exceptions::fake();
        $order = Order::factory()->create(['status' => 'paid']);

        $this->postJson('/admin/orders/_brume/actions/refund', ['target' => 'row', 'ids' => [$order->id]])
            ->assertOk()->assertJsonPath('feedback.toast.message', '已退款');

        expect($order->fresh()->status)->toBe('cancelled');
        // The log insert itself failed on the missing table; nothing else went wrong around it.
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'brume_operation_logs'));
        Exceptions::assertReportedCount(1);
    });
});

it('answers every write normally when building the log context fails', function () {
    Exceptions::fake();
    // The logger's catalog lookups throw; authorization keeps the real catalog.
    app()->instance(OperationLogger::class, new OperationLogger(new class extends BrumeManager
    {
        public function permissions(): Catalog
        {
            throw new RuntimeException('catalog lookup failed');
        }
    }, new Masker));
    $order = Order::factory()->create(['status' => 'paid']);
    $items = collect(['A', 'B'])->map(fn (string $name, int $i) => SortItem::query()->create(['shop_id' => 1, 'name' => $name, 'sort' => $i + 1]));
    oplogSortRoutes();

    $this->postJson('/admin/orders/_brume/actions/refund', ['target' => 'row', 'ids' => [$order->id]])
        ->assertOk()->assertJsonPath('feedback.toast.message', '已退款');
    $this->patchJson("/admin/orders/_brume/cells/{$order->id}", ['column' => 'status', 'value' => 'paid'])->assertOk();
    $this->putJson("/admin/orders/{$order->id}", ['values' => [...$order->fresh()->only(['customer', 'status', 'category', 'note']), 'amount' => (string) $order->amount, 'customer' => '改名']])
        ->assertOk();
    $this->postJson('/admin/log-sorts/_brume/reorder', ['ids' => [$items[1]->id, $items[0]->id]])->assertOk();
    $rows = oplogSheet($this->get('/admin/orders/_brume/export')->assertOk()->streamedContent());

    expect($order->fresh()->only(['status', 'customer']))->toBe(['status' => 'paid', 'customer' => '改名'])
        ->and(SortItem::query()->orderBy('sort')->pluck('name')->all())->toBe(['B', 'A'])
        ->and($rows)->toHaveCount(2)
        ->and(OperationLog::query()->count())->toBe(0);
    Exceptions::assertReportedCount(5);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'catalog lookup failed');
});
