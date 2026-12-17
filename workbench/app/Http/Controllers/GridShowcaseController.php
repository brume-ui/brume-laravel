<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Content;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Models\User;
use Brume\Resource\Resource;
use Brume\Widgets\Button;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Dropdown;
use Illuminate\Database\Eloquent\Builder;
use Workbench\App\Models\ShowcaseItem;

/**
 * Grid 示範: every display, every inline editor and every filter kind on one list.
 */
class GridShowcaseController extends Resource
{
    protected string $model = ShowcaseItem::class;

    protected string $name = '商品';

    protected function query(): Builder
    {
        return parent::query()->with('owner');
    }

    protected function grid(Grid $grid): void
    {
        // owner.name reads a relation on every row: eager load it.
        $grid
            ->title('Grid 示範')
            ->description('每一種顯示方式、行內編輯器和篩選條件各用一次。')
            ->defaultSort('id', 'desc')
            ->quickSearch('name', 'sku')
            ->quickSearchPlaceholder('搜尋品名或貨號');

        if ($this->focusedGrid($grid, (string) request()->query('example', ''))) {
            return;
        }

        $this->columns($grid);
        $this->filters($grid);
        $this->listTools($grid);
    }

    /**
     * 列表工具: the first and last columns stay put, two header groups, the toolbar (a dropdown of
     * two filter links and an action, a link button, the CSV import form, the import log) and a row
     * form that adjusts the stock. Export writes the grouped headers as 「群組／欄名」.
     */
    private function listTools(Grid $grid): void
    {
        $list = fn (array $filter) => route('brume.grid-showcase.index', ['filter' => $filter], false);

        $grid->fixColumns(1, 1)
            ->combine('銷售', ['price', 'stock'])
            ->combine('人氣', ['rating', 'views'])
            ->exportable();

        $grid->tools(
            Dropdown::make('常用檢視')->icon('list-filter')
                ->link('廚房用品', $list(['category' => 'kitchen']))
                ->link('燈具', $list(['category' => 'lighting']))
                ->divider()
                ->action(Action::make('count_sold_out', '檢查缺貨')->icon('package-search')
                    ->handle(function () {
                        $count = ShowcaseItem::query()->where('stock', 0)->count();

                        return Feedback::toast($count > 0 ? 'warning' : 'success', $count > 0 ? "有 {$count} 項商品缺貨" : '沒有缺貨的商品')->refresh();
                    })),
            Button::make('商品分類', route('brume.product-categories.index', [], false))->icon('folder-tree')->variant('ghost'),
            DialogForm::make('匯入庫存', route('brume.stock-imports.create', [], false))->icon('upload'),
            DialogTable::make('匯入紀錄', '匯入紀錄', route('brume.fragments.stock-imports', [], false))->icon('history'),
        );

        // The one exposed row entry: a small form on its own resource (庫存調整), opened for that row.
        $grid->rowActions(
            DialogForm::make('調整庫存', fn (ShowcaseItem $item) => route('brume.showcase-stock.edit', $item, false))
                ->key('adjust_stock')->icon('boxes')->exposed()->size('sm'),
        );
    }

    /** Workbench-only focused examples; every condition uses the public Grid builder. */
    private function focusedGrid(Grid $grid, string $example): bool
    {
        $operator = str_starts_with($example, 'grid.operator.') ? substr($example, strlen('grid.operator.')) : null;
        $operators = ['equal', 'notEqual', 'like', 'ilike', 'startWith', 'endWith', 'gt', 'lt', 'ngt', 'nlt', 'in', 'notIn', 'findInSet', 'date', 'day', 'month', 'year', 'between', 'whereBetween', 'where', 'group', 'hidden'];
        $queries = ['json', 'json-path', 'relation', 'defaults', 'driver-notes', 'sort-custom', 'export-values', 'row-id'];
        $query = str_starts_with($example, 'grid.query.') ? substr($example, strlen('grid.query.')) : null;
        if (! in_array($operator, $operators, true) && ! in_array($query, $queries, true)) {
            return false;
        }
        $grid->title('Grid 聚焦：'.($operator ?? $query))->description('公開 Grid 宣告的資料庫查詢；清除篩選可核對完整集合。')
            ->defaultSort('sku', 'asc')->exportable('grid-focused');
        $grid->column('sku', '貨號')->primary()->sortable();
        $grid->column('name', '品名')->sortable();
        $grid->column('category', '分類')->label(ShowcaseItem::CATEGORIES);
        $grid->column('stock', '庫存')->numeric()->sortable();
        $grid->column('created_at', '建立時間');
        $filters = $grid->filters()->columns(1);
        if ($operator !== null) {
            if (in_array($operator, ['where', 'whereBetween'], true)) {
                if ($operator === 'where') {
                    $filters->where('demo', '庫存相等（callback）', fn (Builder $q, $value) => $q->where('stock', $value)->orWhere('stock', 0))->number();
                } else {
                    $filters->whereBetween('demo', '庫存區間（callback）', fn (Builder $q, $start, $end) => $q->when($start !== null, fn (Builder $q) => $q->where('stock', '>=', $start))->when($end !== null, fn (Builder $q) => $q->where('stock', '<=', $end))->orWhere('stock', 0))->number();
                }
            } elseif ($operator === 'group') {
                $filters->group('demo', '庫存條件', ['equal', 'notEqual', 'like', 'ilike', 'startWith', 'endWith', 'gt', 'lt', 'ngt', 'nlt'], 'stock')->number();
            } elseif ($operator === 'hidden') {
                $filters->hidden('demo', 'category');
            } else {
                $column = match (true) {
                    in_array($operator, ['equal', 'notEqual', 'in', 'notIn'], true) => 'category',
                    in_array($operator, ['like', 'ilike', 'startWith', 'endWith'], true) => 'name',
                    in_array($operator, ['date', 'day', 'month', 'year'], true) => 'created_at',
                    $operator === 'findInSet' => 'note',
                    default => 'stock',
                };
                $filter = $filters->{$operator}('demo', '聚焦篩選', $column);
                if (in_array($operator, ['equal', 'notEqual', 'in', 'notIn'], true)) {
                    $filter->multipleSelect(ShowcaseItem::CATEGORIES);
                } elseif (in_array($operator, ['gt', 'lt', 'ngt', 'nlt', 'between', 'year'], true)) {
                    $filter->number();
                } elseif ($operator === 'date') {
                    $filter->date();
                }
            }
        } elseif ($query === 'json') {
            $filters->in('demo', '包含標籤', 'tags')->json()->multipleSelect(ShowcaseItem::TAGS);
            $filters->notIn('exclude', '排除標籤', 'tags')->json()->multipleSelect(ShowcaseItem::TAGS);
            $grid->column('tags', '標籤')->label(ShowcaseItem::TAGS);
        } elseif ($query === 'json-path') {
            $filters->equal('demo', 'JSON 顏色', 'meta->color')->select(array_map(fn ($color) => $color[0], ShowcaseItem::COLORS));
            $grid->column('meta.color', '顏色');
        } elseif ($query === 'relation') {
            $filters->like('demo', '負責人名稱', 'owner.name');
            $grid->column('owner.name', '負責人');
        } elseif ($query === 'defaults') {
            $filters->equal('demo', '預設廚房分類', 'category')->select(ShowcaseItem::CATEGORIES)->default('kitchen');
        } elseif ($query === 'driver-notes') {
            $filters->ilike('demo', '大小寫包含', 'name');
            $filters->between('minute', '完整結束分鐘', 'created_at')->date(withTime: true);
            $filters->between('day', '完整結束日期', 'created_at')->date();
        } elseif ($query === 'sort-custom') {
            $grid->column('price', '售價反向排序')->sortable(fn (Builder $q, string $direction) => $q->orderBy('price', $direction === 'asc' ? 'desc' : 'asc'));
        } elseif ($query === 'export-values') {
            $grid->column('price', '原始金額')->numeric();
            $grid->column('formatted_price', '格式化金額')->display(fn ($value, ShowcaseItem $item) => number_format((float) $item->price, 2));
            $grid->column('note', '匯出註記')->exportUsing(fn ($value, ShowcaseItem $item) => $item->sku.'：'.$value);
            $grid->column('secret_note', '不匯出的秘密')->exportable(false)->display(fn () => '隱藏');
        } elseif ($query === 'row-id') {
            $grid->column('id', '原始列身份');
        }

        return true;
    }

    protected function form(Form $form): void
    {
        // Needed by the Markdown image upload (its stored directory is brume/{formId}/markdown).
        $form->id('grid-showcase');
        $form->tabs()->viewUrl(fn (ShowcaseItem $item) => route('brume.grid-showcase.index', ['q' => $item->sku], false))
            ->after(['list', 'edit', 'create', 'view']);
        $form->section('基本資料', function (Form $form) {
            $form->idField();
            $locked = fn (?ShowcaseItem $item) => $item?->is_featured ?? false;
            $form->text('name', '品名')->required()->maxLength(100)->readOnly($locked);
            $form->text('sku', '貨號')->required()->maxLength(50)->unique()->readOnly($locked);
            $form->text('slogan', '標語')->required()->maxLength(20);
            $form->select('category', '分類')->options(['stationery' => ['文具', 0], 'kitchen' => ['廚房', 1], 'textile' => ['布品', 1], 'lighting' => ['燈具', 0]])->required()->default('stationery');
            $form->radio('status', '狀態')->options(ShowcaseItem::STATUSES)->required()->default('pending');
        });
        $form->section('銷售', function (Form $form) {
            $form->currency('price', '售價（NT$）')->decimals(2)->min(0)->required()->default(null);
            $form->number('stock', '庫存')->min(0)->required()->default(null);
            $form->decimal('rating', '評分')->decimals(1)->min(0)->max(5)->required()->default(null);
            $form->switch('is_active', '上架')->default(true);
            $form->tags('tags', '標籤')->options(ShowcaseItem::TAGS)->default([]);
            $form->date('released_at', '上市日')->required()->default('2026-10-31');
            $form->dateRange('period', '期間', 'starts_at', 'ends_at');
        });
        $form->section('媒體', function (Form $form) {
            $form->image('cover', '封面');
            $form->multipleImage('gallery', '相簿')->sortable()->max(6)->extra(fn (Form $form) => $form->url('link', '連結'));
            $form->multipleFile('documents', '文件')->accept(['application/pdf', 'text/plain'])->max(5);
        });
        $form->section('其他欄位', function (Form $form) {
            $form->ip('server_ip', '伺服器 IP');
            $form->rate('discount_rate', '折扣率')->decimals(2)->min(0)->max(100);
            $form->slider('volume', '音量')->min(0)->max(100)->step(5);
            $form->range('weight', '重量範圍（kg）', 'weight_min', 'weight_max')->decimals(2);
            $form->icon('icon', '圖示');
            $form->timeRange('business_hours', '營業時間', 'opens_at', 'closes_at');
            $form->time('reminder_at', '提醒時間');
            $form->month('birth_month', '生日月份');
            $form->year('founded_year', '創立年份');
            $form->timezone('timezone', '時區');
            $form->button('查看商品列表', fn (?ShowcaseItem $item) => route('brume.grid-showcase.index', $item ? ['q' => $item->sku] : [], false));
        });
        $form->section('結構型欄位', function (Form $form) {
            $form->keyValue('specs', '商品規格')->keyLabel('項目')->valueLabel('內容')->max(20)->help('例如材質、尺寸、產地；項目不可重複。');
            $form->list('selling_points', '賣點')->max(6)->maxLength(40)->help('每行一個賣點，空白行會被略過。');
            $form->table('size_chart', '尺寸表', function (Form $form) {
                $form->text('size', '尺寸')->required()->maxLength(10);
                $form->number('chest', '胸圍')->min(0);
                $form->number('length', '衣長')->min(0);
                $form->number('shoulder', '肩寬')->min(0);
                $form->select('fit', '版型')->options(['regular' => '標準', 'loose' => '寬鬆'])->default('regular')
                    ->when('loose', fn (Form $form) => $form->text('ease', '寬鬆說明')->required()->maxLength(30));
            })->max(8);
            $form->select('shipping_method', '運送方式')->options(ShowcaseItem::SHIPPING_METHODS)
                ->when('home', fn (Form $form) => $form->select('delivery_slot', '配送時段')->options(ShowcaseItem::DELIVERY_SLOTS)->required())
                ->when('store', fn (Form $form) => $form->select('store_chain', '取貨超商')->options(ShowcaseItem::STORE_CHAINS)->required())
                ->when('pickup', fn (Form $form) => $form->text('pickup_note', '自取備註')->maxLength(30));
            $categories = $form->tree('related_categories', '相關分類')->nodes(ShowcaseItem::CATEGORY_TREE)->expand(false);
            if (request()->boolean('dialog')) {
                $categories->remoteTree(route('brume.category-options', [], false))->searchable();
            }
            $form->listbox('badges', '商品標章')->options(ShowcaseItem::BADGES);
            $form->autocomplete('brand', '品牌')->options(ShowcaseItem::BRANDS)->maxLength(100);
            $form->fieldset('進階設定', function (Form $form) {
                $form->text('internal_code', '內部代碼')->maxLength(8);
                $form->number('warranty_months', '保固月數')->min(0)->max(60);
            })->collapsed();
        });
        $form->section('Markdown 與地圖', function (Form $form) {
            $form->markdown('description_md', '商品介紹')->images()->height(280)->help('支援 GFM 表格與待辦清單；網頁中的 HTML 一律當成文字顯示。');
            $form->map('store', '門市位置', 'store_lat', 'store_lng')->help('點選地圖、拖曳標記、搜尋地名或直接輸入座標。');
        });
        $form->section('其他', function (Form $form) {
            $form->email('contact_email', '聯絡信箱');
            $form->mobile('contact_mobile', '聯絡手機');
            $form->tel('contact_tel', '聯絡電話')->help('市話可加分機，例如 02-2345-6789#123。');
            $form->url('website', '網站');
            $form->embeds('meta', '附加資訊', function (Form $form) {
                $form->select('color', '顏色')->options(array_map(fn (array $color) => $color[0], ShowcaseItem::COLORS))->default('teal');
                $form->textarea('note', '附註')->maxLength(500);
                $form->color('accent', '強調色')->alpha();
            });
            $form->password('secret_note', '秘密備註')->maxLength(255);
            $form->divider();
            $form->display('created_at', '建立時間')->value(fn (ShowcaseItem $item) => $item->created_at?->format('Y-m-d H:i'));
        });
    }

    private function columns(Grid $grid): void
    {
        $colors = array_map(fn (array $color) => $color[0], ShowcaseItem::COLORS);

        // Text, editors and their header filters.
        $grid->column('name', '品名')->primary()->hideable(false)->sortable();
        $grid->column('sku', '貨號')->copyable()->filter('startWith');
        $grid->column('slogan', '標語')->editable(Editor::text(20), ['required', 'string']);
        $grid->column('note', '備註')->editable(Editor::textarea(), ['nullable', 'string', 'max:200'])->filter('input');
        $grid->column('description', '說明')->limit(12)->filter('like');
        $grid->column('category', '分類')->label(ShowcaseItem::CATEGORIES, 'accent')->filter('equal', ShowcaseItem::CATEGORIES);
        $grid->column('status', '狀態')->component('OrderStatus')->filter('checkbox', ShowcaseItem::STATUSES);
        $grid->column('warehouse', '倉庫')->display(fn (string $value) => ShowcaseItem::WAREHOUSES[$value] ?? $value)
            ->editable(Editor::radio(ShowcaseItem::WAREHOUSES))->filter('in', ShowcaseItem::WAREHOUSES);
        $grid->column('price', '售價（NT$）')->numeric()->sortable()->display(fn ($value) => number_format((float) $value, 2))->editable(Editor::currency(decimals: 2), ['required', 'min:0', 'max:99999'])
            ->filter('between');
        $grid->column('stock', '庫存')->numeric()->badge('info')->filter('gt');
        $grid->column('progress', '上架進度')->progressBar()->filter('ngt');
        $grid->column('rating', '評分')->numeric()->editable(Editor::select(ShowcaseItem::RATINGS))->filter('lt');
        $grid->column('views', '瀏覽數')->numeric()->sortable()->filter('nlt');
        $grid->column('channels', '通路')->editable(Editor::checkbox(ShowcaseItem::CHANNELS));
        $grid->column('is_active', '上架')->switch();
        $grid->column('flags', '標記')->switchGroup(['is_featured' => '精選', 'is_new' => '新品']);

        // Displays.
        $grid->column('tags', '標籤')
            ->editable(Editor::tags(ShowcaseItem::TAGS))
            ->label(ShowcaseItem::TAGS);
        $grid->column('meta.color', '顏色')->label($colors);
        $grid->column('images', '圖片')->image(32, 32);
        $grid->column('attachments', '附件')->downloadable();
        $grid->column('qrcode', 'QR Code')->display(fn ($value, ShowcaseItem $item) => 'https://brume.test/items/'.$item->sku)->qrcode();
        $grid->column('website', '商品頁')
            ->display(fn ($value, ShowcaseItem $item) => 'brume.test/'.$item->sku)
            ->link(fn (ShowcaseItem $item) => 'https://brume.test/items/'.$item->sku, external: true);
        $grid->column('detail', '明細')->display(fn () => '查看')->button(fn (ShowcaseItem $item) => '#detail-'.$item->getKey());
        $grid->column('variants', '尺寸庫存')->table(['size' => '尺寸', 'stock' => '庫存']);
        $grid->column('specs', '規格')->display(fn () => '規格')->expand(fn (ShowcaseItem $item) => Content::table(
            ['label' => '項目', 'value' => '內容'],
            [
                ['label' => '分類', 'value' => ShowcaseItem::CATEGORIES[$item->category]],
                ['label' => '倉庫', 'value' => ShowcaseItem::WAREHOUSES[$item->warehouse]],
                ['label' => '顏色', 'value' => ShowcaseItem::COLORS[$item->meta['color'] ?? ''][0] ?? '—'],
            ],
        ), '展開規格');
        $grid->column('story', '介紹')->display(fn () => '介紹')
            ->modal(fn (ShowcaseItem $item) => Content::text($item->description), '商品介紹', '查看介紹');
        $grid->column('owner.name', '負責人');
        $grid->column('released_at', '上市日')->editable(Editor::date());
    }

    private function filters(Grid $grid): void
    {
        $filters = $grid->filters()->columns(2);

        $filters->in('tags', '標籤')->json()->select(ShowcaseItem::TAGS);
        $filters->in('channels', '通路')->json()->checkbox(ShowcaseItem::CHANNELS);
        $filters->equal('color', '顏色', 'meta->color')->select(array_map(fn (array $color) => $color[0], ShowcaseItem::COLORS));

        // Three filters fill one and a half rows of two: newline() starts 庫存條件 on a row of its own.
        $filters->newline();
        $filters->group('stock_rule', '庫存條件', ['equal', 'gt', 'lt'], 'stock')->number();
        $filters->equal('owner', '負責人', 'owner_id')->remoteSelect(User::class, 'name');
        $filters->whereBetween('released', '上市日', function (Builder $query, ?string $start, ?string $end) {
            $query->when($start, fn (Builder $q) => $q->whereDate('released_at', '>=', $start))
                ->when($end, fn (Builder $q) => $q->whereDate('released_at', '<=', $end));
        })->date();

        // No input anywhere: for links such as ?filter[owner_id]=2, shown as a chip.
        $filters->hidden('owner_id');
    }
}
