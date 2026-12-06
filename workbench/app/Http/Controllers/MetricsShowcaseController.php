<?php

namespace Workbench\App\Http\Controllers;

use Brume\Grid\Grid;
use Brume\Metrics\BarCard;
use Brume\Metrics\DonutCard;
use Brume\Metrics\LineCard;
use Brume\Metrics\RadialCard;
use Brume\Metrics\StatCard;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Widgets\Tabs;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use Workbench\App\Metrics\NewCustomersCard;
use Workbench\App\Models\Order;

/**
 * 指標卡 (Route::brumePage('metrics')): every kind of metric card over the seeded 訂單, six of them with a 統計區間
 * switch (近 7 天 / 近 30 天 / 近一年; two of those in the tabs of a Tabs widget, 訂單狀態 in the second), a class-based card
 * (NewCustomersCard), RadialCards with one and three rings, a card whose data closure throws (錯誤示範) and the orders
 * Grid below. Ranges count back from the newest order, not from today, so the seeded demo never goes stale. Every
 * query sits inside a card's data closure: a range switch runs only that card's.
 */
class MetricsShowcaseController
{
    /** @var array<string, string> range value (days) => label */
    public const RANGES = ['7' => '近 7 天', '30' => '近 30 天', '365' => '近一年'];

    private const TWD = ['style' => 'currency', 'currency' => 'TWD', 'maximumFractionDigits' => 0];

    /** 本月目標 on the one-ring RadialCard. */
    private const MONTHLY_GOAL = 50_000;

    public function __invoke(): Page
    {
        return Page::make('指標卡')
            ->description('每張卡的資料都在自己的 closure 裡計算。用右上角的「統計區間」切換時只重算那一張卡，網址會記住選擇；區間從最新一筆訂單往回算。')
            ->row(fn (Row $row) => $row
                ->column(3, StatCard::make('revenue', '營收')
                    ->ranges(self::RANGES, '30')
                    ->format(self::TWD)
                    ->hint('不含已取消的訂單')
                    ->data(fn (?string $range) => $this->revenue($range)))
                ->column(3, StatCard::make('orders', '訂單數')
                    ->ranges(self::RANGES, '7')
                    ->hint('含已取消的訂單')
                    ->data(fn (?string $range) => StatCard::values(
                        value: $this->ordersIn($range)->count(),
                        trend: $this->buckets($range, fn (Builder $orders) => $orders->count()),
                    )))
                ->column(3, NewCustomersCard::make())
                ->column(3, StatCard::make('refund-rate', '退款率（錯誤示範）')
                    ->hint('資料 closure 故意丟出例外，例外會記進 log')
                    ->data(fn () => throw new RuntimeException('指標卡錯誤示範：退款資料來源沒有回應。'))))
            ->row(fn (Row $row) => $row
                ->column(8, LineCard::make('revenue-trend', '營收走勢')
                    ->ranges(self::RANGES, '30')
                    ->description('7 天與 30 天按日、一年按月，不含已取消的訂單')
                    ->xKey('date')->xType('time')
                    ->series([['key' => 'revenue', 'label' => '營收']])
                    ->area()
                    ->valueFormat(self::TWD)
                    ->data(fn (?string $range) => $this->revenueTrend($range)))
                ->column(4, RadialCard::make('monthly-goal', '本月目標')
                    ->description('最新一筆訂單所在月份的營收，目標 NT$'.number_format(self::MONTHLY_GOAL))
                    ->data(fn () => [['label' => '達成率', 'value' => $this->monthRevenue(), 'max' => self::MONTHLY_GOAL]])))
            ->row(fn (Row $row) => $row
                ->column(8, Tabs::make('breakdown')
                    ->tab('categories', '分類營收', BarCard::make('category-revenue', '分類營收')
                        ->ranges(self::RANGES, '365')
                        ->categoryKey('category')
                        ->orientation('horizontal')
                        ->series([['key' => 'revenue', 'label' => '營收']])
                        ->valueFormat(self::TWD)
                        ->data(fn (?string $range) => $this->categoryRevenue($range)))
                    ->tab('status', '訂單狀態', DonutCard::make('order-status', '訂單狀態')
                        ->ranges(self::RANGES, '365')
                        ->centerLabel('筆訂單')
                        ->data(fn (?string $range) => $this->statusCounts($range))))
                ->column(4, RadialCard::make('fulfilment', '訂單進度')
                    ->description('全部訂單中已走到各階段的比例')
                    ->data(fn () => $this->fulfilment())))
            ->row(fn (Row $row) => $row->column(12, $this->grid()));
    }

    /**
     * [from, to] of a range: the $range days up to the newest order (to), from excluded.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function window(?string $range): array
    {
        $to = self::newest();

        return [$to->subDays((int) $range), $to];
    }

    /** When the newest order was placed: where every range ends. */
    private static function newest(): CarbonImmutable
    {
        return CarbonImmutable::parse(Order::query()->max('created_at') ?? 'now');
    }

    /** The orders of $range, or of the $before-th range before it (1 = the range just before). */
    private function ordersIn(?string $range, int $before = 0): Builder
    {
        [$from, $to] = self::window($range);
        $days = (int) $range * $before;

        return Order::query()->where('created_at', '>', $from->subDays($days))->where('created_at', '<=', $to->subDays($days));
    }

    /** @return array{value: int, delta?: float, trend: list<int>} */
    private function revenue(?string $range): array
    {
        $current = (int) $this->ordersIn($range)->where('status', '!=', 'cancelled')->sum('amount');
        $previous = (int) $this->ordersIn($range, 1)->where('status', '!=', 'cancelled')->sum('amount');

        return StatCard::values(
            value: $current,
            delta: $previous > 0 ? $current / $previous - 1 : null,
            trend: $this->buckets($range, fn (Builder $orders) => (int) $orders->where('status', '!=', 'cancelled')->sum('amount')),
        );
    }

    /**
     * $measure over equal slices of $range, oldest first (7 for 近 7 天, 10 for 近 30 天, 12 for 近一年): the sparkline.
     *
     * @param  callable(Builder): int  $measure
     * @return list<int>
     */
    private function buckets(?string $range, callable $measure): array
    {
        [$from, $to] = self::window($range);
        $slices = ['7' => 7, '30' => 10, '365' => 12][$range] ?? 7;
        $seconds = intdiv((int) $from->diffInSeconds($to, true), $slices);

        return array_map(fn (int $i) => $measure(Order::query()
            ->where('created_at', '>', $from->addSeconds($seconds * $i))
            ->where('created_at', '<=', $i === $slices - 1 ? $to : $from->addSeconds($seconds * ($i + 1)))), range(0, $slices - 1));
    }

    /** @return list<array{date: string, revenue: int}> daily for 7 and 30 days, monthly for a year */
    private function revenueTrend(?string $range): array
    {
        [$from, $to] = self::window($range);
        $paid = $this->ordersIn($range)->where('status', '!=', 'cancelled')->get(['amount', 'created_at']);
        $monthly = $range === '365';
        $points = $monthly
            ? array_map(fn (int $i) => $to->startOfMonth()->subMonths(11 - $i), range(0, 11))
            : array_map(fn (int $i) => $to->startOfDay()->subDays((int) $range - 1 - $i), range(0, (int) $range - 1));

        return array_map(fn (CarbonImmutable $point) => [
            'date' => $point->toDateString(),
            'revenue' => (int) $paid->filter(fn (Order $order) => $monthly
                ? $order->created_at->isSameMonth($point)
                : $order->created_at->isSameDay($point))->sum('amount'),
        ], $points);
    }

    /** Revenue of the newest order's month. */
    private function monthRevenue(): int
    {
        $to = self::newest();

        return (int) Order::query()->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $to->startOfMonth())->where('created_at', '<=', $to)->sum('amount');
    }

    /** @return list<array{category: string, revenue: int}> */
    private function categoryRevenue(?string $range): array
    {
        $sums = $this->ordersIn($range)->where('status', '!=', 'cancelled')
            ->selectRaw('category, sum(amount) as revenue')->groupBy('category')->pluck('revenue', 'category');

        return array_map(fn (string $category) => ['category' => $category, 'revenue' => (int) ($sums[$category] ?? 0)], Order::CATEGORIES);
    }

    /** @return list<array{label: string, value: int}> */
    private function statusCounts(?string $range): array
    {
        $counts = $this->ordersIn($range)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return array_map(fn (string $status) => ['label' => Order::STATUS_LABELS[$status], 'value' => (int) ($counts[$status] ?? 0)], Order::STATUSES);
    }

    /** @return list<array{label: string, value: int, max: int}> three rings: paid or later, shipped or later, completed */
    private function fulfilment(): array
    {
        $counts = Order::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $total = max(1, (int) $counts->sum());
        $sum = fn (string ...$statuses) => (int) collect($statuses)->sum(fn (string $status) => $counts[$status] ?? 0);

        return [
            ['label' => '已付款', 'value' => $sum('paid', 'shipped', 'completed'), 'max' => $total],
            ['label' => '已出貨', 'value' => $sum('shipped', 'completed'), 'max' => $total],
            ['label' => '已完成', 'value' => $sum('completed'), 'max' => $total],
        ];
    }

    /** The page's one Grid: the orders, newest first, five per page. Paging it recomputes every card above. */
    private function grid(): Grid
    {
        $grid = Grid::make(Order::query())->title('訂單')->defaultSort('created_at', 'desc')
            ->quickSearch('number', 'customer')->quickSearchPlaceholder('搜尋訂單編號或客戶')->perPage(5);
        $grid->filters()->equal('status', '狀態')->select(Order::STATUS_LABELS);
        $grid->column('number', '訂單編號')->primary();
        $grid->column('customer', '客戶');
        $grid->column('amount', '金額（NT$）')->numeric()->sortable();
        $grid->column('created_at', '建立時間')->sortable()->display(fn (?CarbonInterface $value) => $value?->format('Y-m-d H:i'));

        return $grid;
    }
}
