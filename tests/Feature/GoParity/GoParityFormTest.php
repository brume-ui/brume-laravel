<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Options\OptionSource;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Golden form envelopes for brume-go's form parity test (brume-go dbtest/parity_form_test.go): two
// Resources over fixed rows, time frozen, each variant written to tests/fixtures/go-parity/<variant>.json.
// Regenerate by running this file; brume-go copies the JSON into testdata/laravel/.

class GoParityFormOrder extends Model
{
    protected $table = 'parity_form_orders';

    protected $guarded = [];

    protected $casts = ['amount' => 'integer'];
}

class GoParityFormProduct extends Model
{
    protected $table = 'parity_form_products';

    protected $guarded = [];

    protected $casts = [
        'is_published' => 'boolean',
        'is_preorder' => 'boolean',
        'preorder_ships_at' => 'datetime',
        'erp_updated_at' => 'datetime',
    ];
}

class GoParityFormCategory extends Model
{
    protected $table = 'parity_form_categories';

    protected $guarded = [];
}

const GO_PARITY_FORM_STATUSES = ['pending' => '待付款', 'paid' => '已付款', 'shipped' => '已出貨', 'completed' => '已完成', 'cancelled' => '已取消'];

const GO_PARITY_FORM_CATEGORIES = ['服飾' => '服飾', '家居' => '家居', '3C 周邊' => '3C 周邊'];

class GoParityOrderResource extends Resource
{
    protected string $model = GoParityFormOrder::class;

    protected string $name = '訂單';

    protected function grid(Grid $grid): void
    {
        $grid->column('number', '訂單編號')->primary()->hideable(false);
        $grid->column('customer', '客戶');
        $grid->column('status', '狀態');
        $grid->column('amount', '金額（NT$）')->numeric();

        $grid->filters()->equal('customer', '客戶')->remoteSelect(GoParityFormOrder::query(), 'customer', 'customer');

        $grid->rowActions(
            Action::make('cancel', '取消訂單')
                ->visible(fn (GoParityFormOrder $order) => in_array($order->status, ['pending', 'paid'], true))
                ->form(fn (Form $form) => $form->textarea('reason', '取消原因')->required()->maxLength(200), '取消訂單', '取消訂單')
                ->handle(fn () => Feedback::toast('success', '已取消訂單')->refresh()),
        );
    }

    protected function form(Form $form): void
    {
        $form->presentation('modal')->recordLabel(fn (GoParityFormOrder $order) => $order->number);
        $form->text('customer', '客戶')->required()->maxLength(50);
        $form->currency('amount', '金額')->required()->min(0)->default(null);
        $form->select('status', '狀態')->options(GO_PARITY_FORM_STATUSES)->required()->default('pending');
        $form->select('category', '分類')->options(GO_PARITY_FORM_CATEGORIES)->required()->default('家居');
        $form->textarea('note', '備註')->maxLength(1000);
    }

    protected function quickCreate(Form $form): void
    {
        $form->text('customer', '客戶')->required()->maxLength(50);
        $form->currency('amount', '金額')->required()->min(0)->default(null);
    }
}

class GoParityProductResource extends Resource
{
    protected string $model = GoParityFormProduct::class;

    protected string $name = '商品';

    protected function grid(Grid $grid): void
    {
        $grid->column('identifier', '貨號')->primary()->hideable(false);
        $grid->column('name', '商品名稱');
    }

    protected function form(Form $form): void
    {
        $form->layout('stacked');
        $erpLocked = fn (?GoParityFormProduct $product) => $product?->erp_updated_at !== null;
        $isPreorder = Conditions::eq(Conditions::root('is_preorder'), true);

        $form->section('基本資料', function (Form $form) use ($erpLocked) {
            $form->text('identifier', '貨號')->required()->maxLength(50)->readOnly($erpLocked);
            $form->text('name', '商品名稱')->required()->maxLength(120)->readOnly($erpLocked);
            $form->currency('price', '價格（NT$）')->decimals(0)->min(0)->required()->default(0)->readOnly($erpLocked);
            $form->number('stock', '庫存')->min(0)->required()->default(0)->readOnly($erpLocked);
            $form->text('barcode', '條碼')->maxLength(50);
            $form->switch('is_published', '上架')->default(false);
            $form->display('erp_updated_at', 'ERP 同步時間')->value(fn (GoParityFormProduct $product) => $product->erp_updated_at?->format('Y-m-d H:i'));
        });
        $form->section('圖片', function (Form $form) {
            $form->image('cover', '封面圖');
        });
        $form->section('預購', function (Form $form) use ($isPreorder) {
            $form->switch('is_preorder', '預購商品')->default(false);
            $form->datetime('preorder_ships_at', '預計出貨時間')->required()->showWhen($isPreorder);
            $form->text('preorder_note', '預購說明')->required()->maxLength(255)->showWhen($isPreorder);
        });
        $form->section('銷售與限購', function (Form $form) {
            $form->select('category_id', '分類')
                ->remote(OptionSource::make(fn () => GoParityFormCategory::query()->orderBy('position'))->label('name')->depth('depth'));
            $form->number('per_order_limit', '每單限購')->min(1)->default(null);
            $form->number('total_limit', '總限購')->min(0)->default(null)->help('留空表示不限量；不可小於已售出數量。');
            $form->display('remaining_limit', '剩餘可售');
            $form->display('sold_count', '已售出');
            $form->dateRange('sale_period', '銷售期間', 'sale_starts_on', 'sale_ends_on');
        });
    }
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');

    Schema::create('parity_form_orders', function (Blueprint $table) {
        $table->id();
        $table->string('number');
        $table->string('customer');
        $table->string('status');
        $table->string('category');
        $table->integer('amount');
        $table->text('note')->nullable();
        $table->timestamps();
    });
    Schema::create('parity_form_categories', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('parent_id')->nullable();
        $table->string('name');
        $table->integer('position');
        $table->integer('depth');
    });
    Schema::create('parity_form_products', function (Blueprint $table) {
        $table->id();
        $table->string('identifier');
        $table->string('name');
        $table->integer('price');
        $table->integer('stock');
        $table->string('barcode')->nullable();
        $table->boolean('is_published');
        $table->string('cover')->nullable();
        $table->boolean('is_preorder');
        $table->dateTime('preorder_ships_at')->nullable();
        $table->string('preorder_note')->nullable();
        $table->unsignedBigInteger('category_id')->nullable();
        $table->integer('per_order_limit')->nullable();
        $table->integer('total_limit')->nullable();
        $table->integer('remaining_limit')->nullable();
        $table->integer('sold_count');
        $table->dateTime('erp_updated_at')->nullable();
        $table->date('sale_starts_on')->nullable();
        $table->date('sale_ends_on')->nullable();
        $table->timestamps();
    });

    // [number, customer, status, category, amount, note]
    foreach ([
        ['BR-2001', '王小明', 'pending', '服飾', 1200, null],
        ['BR-2002', 'Alice', 'paid', '家居', 350, '請於週末配送'],
        ['BR-2003', '林美玲', 'shipped', '3C 周邊', 45800, null],
    ] as [$number, $customer, $status, $category, $amount, $note]) {
        DB::table('parity_form_orders')->insert([
            'number' => $number, 'customer' => $customer, 'status' => $status, 'category' => $category,
            'amount' => $amount, 'note' => $note, 'created_at' => '2026-11-20 09:00:00', 'updated_at' => '2026-11-20 09:00:00',
        ]);
    }

    // [parent_id, name, position, depth]
    foreach ([[null, '服飾', 1, 0], [1, '外套', 2, 1], [null, '家居', 3, 0]] as [$parent, $name, $position, $depth]) {
        DB::table('parity_form_categories')->insert(['parent_id' => $parent, 'name' => $name, 'position' => $position, 'depth' => $depth]);
    }

    // An ERP-locked preorder product with a cover, a category and a sale period.
    DB::table('parity_form_products')->insert([
        'identifier' => 'P-001', 'name' => '棉質外套', 'price' => 1590, 'stock' => 12, 'barcode' => '4710001',
        'is_published' => true, 'cover' => 'brume/parity/cover-1.jpg', 'is_preorder' => true,
        'preorder_ships_at' => '2026-12-20 09:30:00', 'preorder_note' => '十二月下旬出貨', 'category_id' => 2,
        'per_order_limit' => 3, 'total_limit' => 100, 'remaining_limit' => 97, 'sold_count' => 3,
        'erp_updated_at' => '2026-11-20 12:00:00', 'sale_starts_on' => '2026-12-01', 'sale_ends_on' => '2026-12-31',
        'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
    ]);

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeResource('parity-form-orders', GoParityOrderResource::class)->names('brume.parity-form-orders');
            Route::brumeResource('parity-form-products', GoParityProductResource::class)->names('brume.parity-form-products');
        });
    Route::getRoutes()->refreshNameLookups();
});

it('writes the Go form parity envelope', function (string $variant, string $uri, bool $dialog, ?array $permissions) {
    $this->actingAs($permissions === null ? brumeUser() : brumeUserWith($permissions), 'brume');

    $envelope = $dialog
        ? $this->getJson($uri, ['X-Brume-Form' => '1'])->assertOk()->json()
        : $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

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
    'form-orders-index' => ['form-orders-index', '/admin/parity-form-orders', false, null],
    'form-orders-create' => ['form-orders-create', '/admin/parity-form-orders/create', false, null],
    'form-orders-create-dialog' => ['form-orders-create-dialog', '/admin/parity-form-orders/create', true, null],
    'form-orders-edit' => ['form-orders-edit', '/admin/parity-form-orders/1/edit', false, null],
    'form-orders-edit-dialog' => ['form-orders-edit-dialog', '/admin/parity-form-orders/2/edit', true, null],
    // May create but not update: the after picker loses 繼續編輯.
    'form-orders-create-viewonly' => ['form-orders-create-viewonly', '/admin/parity-form-orders/create', false, ['parity-form-orders.view', 'parity-form-orders.create']],
    'form-products-create' => ['form-products-create', '/admin/parity-form-products/create', false, null],
    'form-products-edit' => ['form-products-edit', '/admin/parity-form-products/1/edit', false, null],
]);
