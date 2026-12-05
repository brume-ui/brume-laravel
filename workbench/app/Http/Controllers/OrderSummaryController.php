<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Widgets\Alert;
use Brume\Widgets\Callout;
use Brume\Widgets\Card;
use Brume\Widgets\Code;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Dropdown;
use Brume\Widgets\Fragment;
use Brume\Widgets\Markdown;
use Brume\Widgets\Modal;
use Brume\Widgets\Table;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Workbench\App\Models\Order;

/**
 * 訂單摘要: tabs over the orders (a table, the page's one Grid, a card, Markdown, code and a link tab), and a title bar with
 * a DialogForm (new order, the 訂單 resource's create route), a paginated DialogTable and a lazy Modal. The Grid's
 * toolbar has a Dropdown of two links and an action with a confirm and a form.
 */
class OrderSummaryController
{
    public function __invoke(): Page
    {
        $counts = Order::query()->selectRaw('status, count(*) as total, sum(amount) as amount')->groupBy('status')->get()->keyBy('status');
        $open = (int) ($counts->get('pending')?->total ?? 0) + (int) ($counts->get('paid')?->total ?? 0);

        return Page::make('訂單摘要')
            ->description('用分頁整理訂單的各種檢視；右上角的按鈕開啟表單、表格與延遲載入的說明。')
            ->row(fn (Row $row) => $row->column(12, Card::make('訂單', $this->tabs($counts, $open))->tools(
                DialogForm::make('新增訂單', route('brume.orders.create', [], false))->icon('plus')->variant('primary')->size('lg'),
                DialogTable::make('訂單紀錄', '訂單紀錄', route('brume.fragments.order-history', [], false))->size('lg'),
                Modal::make('統計說明', '統計說明')->lazy(route('brume.fragments.order-notes', [], false))->tooltip('數字怎麼算'),
            )));
    }

    private function tabs($counts, int $open): Tabs
    {
        $labels = Order::STATUS_LABELS;

        return Tabs::make('summary')
            ->tab('status', '狀態統計', Table::make(
                ['status' => '狀態', 'total' => '筆數', 'amount' => '金額（NT$）'],
                array_map(fn (string $status) => [
                    Table::badge($labels[$status], $status === 'cancelled' ? 'danger' : ($status === 'pending' ? 'warning' : 'neutral')),
                    (string) ($counts->get($status)?->total ?? 0),
                    number_format((int) ($counts->get($status)?->amount ?? 0)),
                ], Order::STATUSES),
            )->align('total', 'end')->align('amount', 'end')->striped())
            ->tab('recent', '最近訂單', $this->grid())
            ->tab('cards', '重點', Card::make('待處理', Text::make(sprintf('%d 筆訂單等待付款或出貨。', $open)))->tone($open > 0 ? 'warning' : 'success'))
            ->tab('notes', '說明', Markdown::make("## 怎麼看這頁\n\n- **狀態統計**依訂單目前的狀態分組。\n- **待處理**是待付款加上已付款、尚未出貨的訂單。\n\n詳細的訂單請到[訂單列表](/admin/orders)。"))
            ->tab('sql', '查詢', Callout::make('下面是這頁用的查詢，只讀取、不改動資料。')->tone('info'), Code::make("select status, count(*), sum(amount)\nfrom orders\ngroup by status;")->language('sql'))
            ->link('orders', '訂單列表', route('brume.orders.index', [], false))
            ->badge('cards', $open)
            ->tooltip('cards', '待付款與待出貨的訂單數');
    }

    /** The page's one Grid, in the second tab: searchable, sortable and paged, answering on this page's own URL. */
    private function grid(): Grid
    {
        $grid = Grid::make(Order::query())->title('最近訂單')->defaultSort('created_at', 'desc')
            ->quickSearch('number', 'customer')->quickSearchPlaceholder('搜尋訂單編號或客戶')->perPage(5);
        $grid->filters()->equal('status', '狀態')->select(Order::STATUS_LABELS);
        $grid->column('number', '訂單編號')->primary()->sortable();
        $grid->column('customer', '客戶')->sortable();
        $grid->column('amount', '金額（NT$）')->numeric()->sortable();
        $grid->column('created_at', '建立時間')->sortable()->display(fn (?CarbonInterface $value) => $value?->format('Y-m-d H:i'));

        // A toolbar dropdown on the embedded Grid: two filter links that keep this tab, and an action that
        // asks first, then takes a short note; afterwards the Grid reloads with its query and the tab hash.
        $status = fn (string $code) => route('brume.order-summary', ['filter' => ['status' => $code]], false).'#summary=recent';
        $grid->tools(Dropdown::make('交接')->icon('clipboard-list')
            ->link('只看待付款', $status('pending'))
            ->link('只看已付款', $status('paid'))
            ->divider()
            ->action(Action::make('handover', '寫交接備註')->icon('notebook-pen')
                ->confirm('要寫一則交接備註嗎？', '備註只會出現在通知裡，不會改動任何訂單。', '開始寫')
                ->form(fn (Form $form) => $form->text('memo', '備註')->required()->maxLength(100), '交接備註', '送出')
                ->handle(fn (Collection $orders, Request $request, array $input) => Feedback::toast('success', '已記下交接備註：'.$input['memo'])->refresh())));

        return $grid;
    }

    /** The lazy "統計說明" modal. */
    public function notes(): Fragment
    {
        return Fragment::make(
            Alert::make('數字每次打開這個對話框都會重新計算。')->info(),
            Markdown::make("金額不含運費；已取消的訂單仍計入筆數。\n\n> 這是示範資料，沒有對應的實際交易。"),
        );
    }
}
