<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Page\Column;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Widgets\Alert;
use Brume\Widgets\Box;
use Brume\Widgets\Button;
use Brume\Widgets\Callout;
use Brume\Widgets\Card;
use Brume\Widgets\Code;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Divider;
use Brume\Widgets\Dropdown;
use Brume\Widgets\Fragment;
use Brume\Widgets\Html;
use Brume\Widgets\Markdown;
use Brume\Widgets\Modal;
use Brume\Widgets\Table;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Http\JsonResponse;
use Workbench\App\Models\NavMenu;
use Workbench\App\Models\Order;
use Workbench\App\Models\ProductCategory;

/**
 * Widgets 總覽: every page widget in each of its states, with invented copy only. Also hosts the demo
 * fragment routes that a lazy Modal reads (including the ones that fail on purpose, for the
 * error-and-retry check).
 */
class WidgetGalleryController
{
    /** Rows of the long table inside the collapsed card: the page must stay quick with them folded away. */
    public const LONG_TABLE_ROWS = 500;

    public function __invoke(): Page
    {
        return Page::make('Widgets 總覽')
            ->description('每一種 widget 和它的各種狀態。內容都是虛構的示範資料。')
            ->row(
                fn (Row $row) => $row
                    ->column(6, $this->alerts())
                    ->column(6, $this->callouts()),
                fn (Row $row) => $row
                    ->column(4, Card::make('一般卡片', Text::make('卡片可以放任何 widget。'))->description('帶說明文字'))
                    ->column(4, Card::make('可收合的卡片', Text::make('點標題列的按鈕可以收合這張卡片。'))->collapsible())
                    ->column(4, Box::make('Box 與色條', Text::make('Box 與 Card 相同，色調以頂端的色條表示。'))->tone('success')),
                fn (Row $row) => $row->column(12, $this->tools()),
                fn (Row $row) => $row->column(12, $this->triggers()),
                // A bare node becomes a full-width row of its own; a built Row is added as it is.
                Callout::make('這個 Callout 直接傳給 Page::row()，自成一列。')->tone('accent'),
                Row::make()->column(4, Text::make('預先建好的 Row，三欄各 4。'))->column(4, Text::make('第二欄'))->column(4, Text::make('第三欄')),
                fn (Row $row) => $row->column(12, $this->layout()),
                fn (Row $row) => $row->column(12, $this->tabs(), $this->linkTabs()),
                fn (Row $row) => $row->column(12, $this->tables(), $this->emptyTable()),
                fn (Row $row) => $row
                    ->column(6, $this->text())
                    ->column(6, $this->codeAndMarkdown()),
                fn (Row $row) => $row
                    ->column(6, Box::make('新增分類（表單一）', $this->categoryForm())->description('送到分類資料；名稱不能與現有分類重複。'))
                    ->column(6, Box::make('新增選單（表單二）', $this->menuForm())->description('送到網站選單；兩個表單各有自己的「名稱」欄位。')),
                fn (Row $row) => $row->column(12, $this->failures()),
                fn (Row $row) => $row->column(12, $this->longTable()),
            );
    }

    /** Two forms on one page, each with its own `name` field, id and submit target. */
    private function categoryForm(): Form
    {
        $form = Form::make(ProductCategory::class)->id('gallery-category')->name('分類')
            ->submitTo('post', route('brume.category-entries.store', [], false))
            ->urls(fn (ProductCategory $saved) => ['list' => route('brume.category-board', [], false), 'edit' => route('brume.product-categories.edit', ['_brume_record' => $saved->getKey()], false), 'create' => route('brume.widgets', [], false)]);
        $form->text('name', '分類名稱')->required()->maxLength(80);

        return $form;
    }

    private function menuForm(): Form
    {
        $form = Form::make(NavMenu::class)->id('gallery-menu')->name('選單')
            ->submitTo('post', route('brume.nav-menus.store', [], false))
            ->urls(fn (NavMenu $saved) => ['list' => route('brume.nav-menus.index', [], false), 'edit' => route('brume.nav-menus.edit', ['_brume_record' => $saved->getKey()], false), 'create' => route('brume.widgets', [], false)])
            // Declared on purpose: this form follows the after() default (to the menu list); 表單一 does not and reloads in place.
            ->after(['list'], 'list');
        $form->text('name', '選單名稱')->required()->maxLength(80);

        return $form;
    }

    private function alerts(): Card
    {
        return Card::make('Alert',
            Alert::make('這是一則一般提示。')->info(),
            Alert::make('設定已經儲存。', '完成')->success(),
            Alert::make('庫存偏低，請盡快補貨。')->warning(),
            Alert::make('付款失敗，請改用其他方式。', '錯誤')->danger(),
            Alert::make('這是一則中性色調的提示。', '備註')->tone('neutral'),
            Alert::make('這則提示可以關閉。')->dismissible(),
        );
    }

    private function callouts(): Card
    {
        return Card::make('Callout',
            Callout::make('中性的備註，適合補充說明。', '備註')->tone('neutral'),
            Callout::make('強調色的提醒。')->tone('accent'),
            Callout::make('一切運作正常。', '成功')->tone('success'),
            Callout::make('這個動作無法復原。', '注意')->tone('warning'),
            Callout::make('刪除後資料會消失。', '危險')->tone('danger'),
            Callout::make('資訊型的說明，不含標題。')->tone('info'),
        );
    }

    /** A card whose title bar holds every kind of tool. */
    private function tools(): Card
    {
        return Card::make('工具列', Text::make('標題列右側的按鈕、選單與對話框。'))
            ->description('按鈕連結、下拉選單、靜態與延遲載入的 Modal、分頁的 DialogTable')
            ->tools(
                Button::make('訂單', route('brume.orders.index', [], false))->variant('outline')->tooltip('前往訂單列表'),
                Button::make('另開的連結', 'https://example.test/outside')->variant('ghost')->newTab(),
                Dropdown::make('更多')->icon('ellipsis')->variant('secondary')->tooltip('更多連結')
                    ->link('Grid 示範', route('brume.grid-showcase.index', [], false))
                    ->link('元件展示', route('brume.components', [], false))
                    ->divider()
                    ->link('說明文件（另開）', 'https://example.test/docs', newTab: true)
                    ->link('停用的項目', route('brume.auth.users.index', [], false))
                    ->disabled('停用的項目'),
                Modal::make('靜態 Modal', '靜態內容')->tooltip('對話框打開時不發出請求')->body(
                    Markdown::make("這段內容**隨頁面一起送出**，打開時不再發出請求。\n\n- 第一項\n- 第二項"),
                    Alert::make('Modal 裡不能放 Grid 或表單。')->info(),
                ),
                Modal::make('延遲載入', '延遲載入的內容')->lazy(route('brume.fragments.gallery-details', [], false)),
                DialogTable::make('分頁表格', '最近的訂單', route('brume.fragments.order-history', [], false))->size('lg'),
            );
    }

    /** Every trigger option of the three dialog widgets: icon, a non-default variant, tooltip and size. */
    private function triggers(): Card
    {
        return Card::make('對話框的按鈕樣式', Text::make('Modal、DialogForm、DialogTable 的觸發按鈕可以有圖示、樣式、提示和對話框大小。'))
            ->tools(
                Modal::make('圖示 Modal', '小對話框')->icon('info')->variant('ghost')->tooltip('小尺寸')->size('sm')->body(Text::make('size(\'sm\') 的靜態內容。')),
                DialogForm::make('新增選單', route('brume.nav-menus.create', [], false))->icon('plus')->variant('secondary')->tooltip('開啟表單')->size('md'),
                DialogTable::make('危險樣式', '訂單紀錄（大）', route('brume.fragments.order-history', [], false))->icon('table')->variant('danger')->size('lg'),
            );
    }

    /** Rows, columns and nesting: Row::make(), Column::add(), a Column closure and a row nested in a column. */
    private function layout(): Card
    {
        return Card::make('版面：欄、巢狀列與 flush', Row::make()
            ->column(6, fn (Column $column) => $column->add(Text::make('用 Column 的 add() 放進來的文字。'))->row(
                fn (Row $nested) => $nested->column(6, Text::make('巢狀列左'))->column(6, Text::make('巢狀列右')),
            ))
            ->column(6, Card::make('flush 卡片', Table::make(['a' => '欄位', 'b' => '說明'], [['flush()', '內容貼齊卡片邊緣']])->striped())->flush()))
            ->description('Card::flush() 讓內容貼齊卡片邊緣，不留內距。');
    }

    private function tabs(): Card
    {
        return Card::make('Tabs', Tabs::make('gallery')
            ->tab('table', '表格', Table::make(['name' => '品項', 'qty' => '數量'], [['馬克杯', '12'], ['亞麻桌巾', '4']])->align('qty', 'end'))
            ->tab('text', '文字', Text::make('第二個分頁。網址 hash 會記住目前的分頁。'))
            ->tab('badge', '待處理', Alert::make('這個分頁有徽章與提示。')->warning())
            ->link('docs', '訂單摘要', route('brume.order-summary', [], false))
            ->badge('badge', 3)
            ->tooltip('badge', '三筆待處理'));
    }

    /** A link tab marked active (the page it leads to is "this" one) next to a content tab. */
    private function linkTabs(): Card
    {
        return Card::make('Tabs：標為目前頁的連結分頁', Tabs::make('links')
            ->tab('content', '內容分頁', Text::make('這個分頁組的選取狀態沿用連結分頁的 active。'))
            ->link('current', '目前頁（active）', route('brume.widgets', [], false), active: true));
    }

    private function tables(): Card
    {
        return Card::make('Table', Table::make(
            ['number' => '訂單編號', 'status' => '狀態', 'customer' => '客戶', 'amount' => '金額'],
            [
                ['BR-DEMO-001', Table::badge('已付款', 'info'), Table::link('林小晴', route('brume.auth.users.index', [], false)), '1,280'],
                ['BR-DEMO-002', Table::badge('已完成', 'success'), '陳大文', '860'],
                ['BR-DEMO-003', Table::badge('已取消', 'danger'), Table::link('外部網站', 'https://example.test/customer', newTab: true), '2,400'],
                ['BR-DEMO-004', Table::badge('待付款', 'warning'), '王小美', '530'],
                ['BR-DEMO-005', Table::badge('新訂單', 'accent'), '黃小安', '710'],
            ],
        )->align('amount', 'end')->tooltip('status', '訂單目前的處理階段')->striped())
            ->description('徽章、連結、對齊、表頭提示與斑馬紋');
    }

    private function emptyTable(): Card
    {
        return Card::make('空的 Table', Table::make(['name' => '品項', 'qty' => '數量'], [])->empty('目前沒有資料'));
    }

    private function text(): Card
    {
        return Card::make('文字、分隔線與 HTML',
            Text::make('滑過或聚焦這段文字會出現提示。')->tooltip('這是文字的提示'),
            Divider::make(),
            Divider::make('分隔線加標籤'),
            // Text is text: markup in a widget string stays visible as characters.
            Text::make('<script>window.__xss = 1</script><img src=x onerror="window.__xss = 1">'),
            Html::make('<p>只有 <strong>Html</strong> widget 可以放 HTML，並且會先經過淨化。</p>'),
            Button::make('主要按鈕', route('brume.order-summary', [], false))->variant('primary'),
            Button::make('次要按鈕', route('brume.order-summary', [], false))->variant('secondary'),
            Button::make('危險按鈕', route('brume.order-summary', [], false))->variant('danger')->tooltip('只是連結'),
        );
    }

    private function codeAndMarkdown(): Card
    {
        return Card::make('Markdown 與 Code',
            Markdown::make("### 小標題\n\n文字可以有**粗體**、*斜體*與[連結](https://example.test/markdown)。\n\n| 欄位 | 說明 |\n| --- | --- |\n| 甲 | 第一欄 |"),
            Code::make("<?php\n\nRoute::brumePage('widgets', WidgetGalleryController::class);")->language('php')->lineNumbers(),
            Code::make("composer require brume/laravel\nphp artisan brume:install")->language('bash'),
        );
    }

    /** Lazy modals whose routes fail on purpose: each shows an error with a retry button. */
    private function failures(): Card
    {
        return Card::make('讀取失敗的情況', Text::make('這幾個延遲載入的 Modal 會故意失敗，用來確認錯誤訊息與「重試」按鈕。'))
            ->tools(
                Modal::make('伺服器錯誤', '伺服器錯誤')->lazy(route('brume.fragments.fail', ['kind' => 'server'], false)),
                Modal::make('找不到', '找不到')->lazy(route('brume.fragments.fail', ['kind' => 'missing'], false)),
                Modal::make('內容無效', '內容無效')->lazy(route('brume.fragments.fail', ['kind' => 'invalid'], false)),
            );
    }

    /** 500 rows, folded away: loading and scrolling the page must not get slower with it. */
    private function longTable(): Card
    {
        $rows = array_map(fn (int $i) => [sprintf('ROW-%03d', $i), '項目 '.$i, (string) ($i * 10)], range(1, self::LONG_TABLE_ROWS));

        return Card::make('收合的長表格（'.self::LONG_TABLE_ROWS.' 列）', Table::make(['id' => '編號', 'name' => '名稱', 'value' => '數值'], $rows)->align('value', 'end'))
            ->collapsible(collapsed: true);
    }

    /** The lazy Modal "延遲載入": a Fragment of two widgets. */
    public function details(): Fragment
    {
        return Fragment::make(
            Alert::make('這段內容是打開對話框時才向伺服器要的。')->info(),
            Markdown::make("伺服器時間之外的內容都是**固定的示範文字**。\n\n1. 第一步\n2. 第二步"),
            Table::make(['key' => '項目', 'value' => '值'], [['範例', '1'], ['範例', '2']]),
        );
    }

    /** The paginated DialogTable: the newest orders, five per page. */
    public function history(): Table
    {
        $page = Fragment::requestedPage();
        $perPage = 5;
        $orders = Order::query()->latest('created_at')->latest('id')->skip(($page - 1) * $perPage)->take($perPage + 1)->get();

        return Table::make(
            ['number' => '訂單編號', 'customer' => '客戶', 'status' => '狀態', 'amount' => '金額'],
            $orders->take($perPage)->map(fn (Order $order) => [
                $order->number,
                $order->customer,
                Table::badge(Order::STATUS_LABELS[$order->status] ?? $order->status, $order->status === 'cancelled' ? 'danger' : 'neutral'),
                number_format($order->amount),
            ])->all(),
        )->align('amount', 'end')->empty('沒有訂單')->page($page, $orders->count() > $perPage);
    }

    /** Fragment routes that do not work: 500, 404 and a body that is not a fragment (a request that never answers is simulated in the browser test). */
    public function fail(string $kind): JsonResponse
    {
        abort_unless(request()->header(Fragment::HEADER) === '1', 404);

        return match ($kind) {
            'server' => abort(500, '示範用的伺服器錯誤'),
            'invalid' => response()->json(['nodes' => 'not a list']),
            default => abort(404),
        };
    }
}
