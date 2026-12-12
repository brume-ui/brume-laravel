<?php

use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\JsonSchema;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Golden envelopes for brume-go's parity test (brume-go dbtest/parity_test.go): two grids over
// fixed rows, time frozen, each variant written to tests/fixtures/go-parity/<variant>.json.
// Regenerate by running this file; brume-go copies the JSON into testdata/laravel/.

class GoParityOrder extends Model
{
    protected $table = 'parity_orders';

    protected $guarded = [];
}

class GoParityProduct extends Model
{
    protected $table = 'parity_products';

    protected $guarded = [];

    protected $casts = ['is_published' => 'boolean', 'is_bundle' => 'boolean'];
}

const GO_PARITY_STATUSES = [
    'pending' => ['待付款', 'warning'],
    'paid' => ['已付款', 'info'],
    'shipped' => ['已出貨', 'accent'],
    'completed' => ['已完成', 'success'],
    'cancelled' => ['已取消', 'danger'],
];

const GO_PARITY_CATEGORIES = ['服飾' => '服飾', '家居' => '家居', '3C 周邊' => '3C 周邊'];

function goParityOrdersGrid(): Grid
{
    $labels = array_map(fn (array $status) => $status[0], GO_PARITY_STATUSES);

    $grid = Grid::make(GoParityOrder::class)
        ->title('訂單')
        ->defaultSort('created_at', 'desc')
        ->quickSearch('number', 'customer')
        ->quickSearchPlaceholder('搜尋訂單編號或客戶')
        ->perPage(15)
        ->perPageOptions([15, 50, 100])
        ->deletable()
        ->exportable();

    $grid->column('number', '訂單編號')->primary()->hideable(false);
    $grid->column('customer', '客戶');
    $grid->column('status', '狀態')->label(GO_PARITY_STATUSES)->editable(Editor::select($labels));
    $grid->column('category', '分類');
    $grid->column('amount', '金額（NT$）')->numeric()->sortable()->display(fn (int $value) => number_format($value));
    $grid->column('created_at', '建立時間')->sortable()
        ->display(fn (?CarbonInterface $value) => $value?->format('Y-m-d H:i'));
    $grid->column('updated_at', '更新時間')->hidden();

    $filters = $grid->filters();
    $filters->equal('status', '狀態')->select($labels);
    $filters->in('category', '分類')->multipleSelect(GO_PARITY_CATEGORIES);
    $filters->like('customer', '客戶');
    $filters->between('amount', '金額（NT$）')->number();
    $filters->between('created_at', '建立時間')->date();
    $filters->scope('this_month', '本月', fn (Builder $query) => $query->whereBetween(
        'created_at',
        [now()->startOfMonth(), now()->endOfMonth()],
    ));
    $filters->selector('stage', '階段', $labels, multiple: true, column: 'status');

    $grid->rowActions(
        Action::make('ship', '標記出貨')->icon('truck')->exposed()
            ->visible(fn (GoParityOrder $order) => $order->status === 'paid')
            ->handle(fn () => Feedback::toast('success', '已出貨')),
    );
    $grid->batchActions(
        Action::make('ship', '標記出貨')->icon('truck')
            ->confirm('將 {count} 筆訂單標記為已出貨？', '只有已付款的訂單會改成已出貨。', '出貨')
            ->handle(fn () => Feedback::toast('success', '已出貨')),
    );

    return $grid;
}

function goParityProductsGrid(): Grid
{
    $grid = Grid::make(GoParityProduct::class)
        ->title('商品')
        ->quickSearch('identifier', 'name')
        ->quickSearchPlaceholder('搜尋貨號或商品名稱')
        ->deletable()
        ->exportable('products');

    $grid->column('identifier', '貨號')->primary()->hideable(false);
    $grid->column('name', '商品名稱');
    $grid->column('price', '價格（NT$）')->numeric()->display(fn ($value) => number_format((float) $value));
    $grid->column('is_published', '上架')->switch();
    $grid->column('is_bundle', '組合商品')->label([0 => '單品', 1 => '組合'], 'accent');

    $filters = $grid->filters();
    $filters->equal('is_published', '上架狀態')->select([1 => '已上架', 0 => '未上架']);
    $filters->equal('category_id', '分類')->select([1 => '服飾', 2 => '家居']);
    $filters->equal('is_bundle', '商品類型')->select([0 => '單品', 1 => '組合商品']);

    return $grid;
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');

    Schema::create('parity_orders', function (Blueprint $table) {
        $table->id();
        $table->string('number');
        $table->string('customer');
        $table->string('status');
        $table->string('category');
        $table->integer('amount');
        $table->timestamps();
    });
    Schema::create('parity_products', function (Blueprint $table) {
        $table->id();
        $table->string('identifier');
        $table->string('name');
        $table->integer('price');
        $table->boolean('is_published');
        $table->boolean('is_bundle');
        $table->unsignedBigInteger('category_id');
        $table->timestamps();
    });

    // [number, customer, status, category, amount, created_at, updated_at]
    foreach ([
        ['BR-1001', '王小明', 'paid', '服飾', 1200, '2026-11-03 09:00:00', '2026-11-03 09:30:00'],
        ['BR-1002', 'Alice', 'paid', '家居', 350, '2026-11-15 14:20:00', '2026-11-16 08:00:00'],
        ['BR-1003', '林美玲', 'shipped', '3C 周邊', 45800, '2026-12-01 08:05:00', '2026-12-01 09:00:00'],
        ['BR-1004', 'Andy', 'paid', '服飾', 99, '2026-12-01 09:59:00', '2026-12-01 09:59:00'],
        ['BR-1005', '陳大文', 'completed', '家居', 1234567, '2026-10-20 18:45:00', '2026-10-25 10:00:00'],
        ['BR-1006', 'Amber', 'paid', '3C 周邊', 560, '2026-11-28 11:11:00', '2026-11-28 11:11:00'],
        ['BR-1007', '王小明', 'cancelled', '服飾', 780, '2026-12-01 07:30:00', '2026-12-01 07:45:00'],
    ] as [$number, $customer, $status, $category, $amount, $createdAt, $updatedAt]) {
        DB::table('parity_orders')->insert([
            'number' => $number, 'customer' => $customer, 'status' => $status, 'category' => $category,
            'amount' => $amount, 'created_at' => $createdAt, 'updated_at' => $updatedAt,
        ]);
    }

    // [identifier, name, price, is_published, is_bundle, category_id]
    foreach ([
        ['P-001', '棉質T恤', 590, true, false, 1],
        ['P-002', '亞麻抱枕', 1280, false, false, 2],
        ['P-003', '居家組合', 2990, true, true, 2],
    ] as [$identifier, $name, $price, $published, $bundle, $category]) {
        DB::table('parity_products')->insert([
            'identifier' => $identifier, 'name' => $name, 'price' => $price, 'is_published' => $published,
            'is_bundle' => $bundle, 'category_id' => $category,
            'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
    }

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeGrid('parity-orders', fn () => goParityOrdersGrid())
                ->abilities(['create', 'update', 'delete', 'export'])->name('brume.parity-orders');
            Route::brumeGrid('parity-products', fn () => goParityProductsGrid())
                ->abilities(['create', 'update', 'delete', 'export'])->name('brume.parity-products');
        });
    Route::getRoutes()->refreshNameLookups();
});

it('writes the Go parity envelope', function (string $variant, string $uri, ?array $permissions) {
    $this->actingAs($permissions === null ? brumeUser() : brumeUserWith($permissions), 'brume');

    $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);

    $dir = dirname(__DIR__, 2).'/fixtures/go-parity';
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents(
        "{$dir}/{$variant}.json",
        json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n",
    );
})->with([
    'orders-default' => ['orders-default', '/admin/parity-orders', null],
    'orders-query' => ['orders-query', '/admin/parity-orders?sort=-amount&q=A&filter[status]=paid&filter[amount][start]=100&per_page=50', null],
    'orders-scope' => ['orders-scope', '/admin/parity-orders?scope=this_month&filter[stage][]=paid&filter[stage][]=shipped', null],
    'orders-readonly' => ['orders-readonly', '/admin/parity-orders', ['parity-orders.view']],
    'products-default' => ['products-default', '/admin/parity-products', null],
]);
