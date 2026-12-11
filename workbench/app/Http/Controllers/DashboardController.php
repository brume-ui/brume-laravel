<?php

namespace Workbench\App\Http\Controllers;

use Brume\Facades\Brume;
use Brume\Metrics\BarCard;
use Brume\Metrics\DonutCard;
use Brume\Metrics\LineCard;
use Brume\Metrics\StatCard;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Widgets\Alert;
use Brume\Widgets\Callout;
use Brume\Widgets\Card;
use Brume\Widgets\Text;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Workbench\App\Models\Order;
use Workbench\App\Models\ShowcaseItem;

/**
 * Workbench home (config brume.home), a Page: an Alert while a showcase item is sold out, then Brume's built-in metric
 * cards (Brume\Metrics) fed from the seeded 訂單: four StatCards, 每週營收, 訂單狀態 and 分類營收. None has a range
 * switch (the 指標卡 page shows those). The orders are read once, by whichever card or hint asks first.
 */
class DashboardController
{
    /** Months in the stat cards' sparklines. */
    private const MONTHS = 6;

    /** Weeks in the revenue line. The seed has one order every three days, too sparse to plot daily. */
    private const WEEKS = 12;

    private const TWD = ['style' => 'currency', 'currency' => 'TWD', 'maximumFractionDigits' => 0];

    /** @var Collection<int, Order>|null every order, oldest first, read once by the first card that asks */
    private ?Collection $orders = null;

    /** @var list<array<string, int>>|null */
    private ?array $months = null;

    public function __invoke(): Page
    {
        $page = Page::make('儀表板');

        // Only while the condition holds: the Alert is absent from a page with nothing to report.
        $soldOut = ShowcaseItem::query()->where('stock', 0)->count();
        if ($soldOut > 0) {
            $page->body(Alert::make("Grid 示範中有 {$soldOut} 項商品庫存為 0，請盡快補貨或下架。", '庫存提醒')->warning());
        }

        return $page
            ->row(fn (Row $row) => $row
                ->column(3, $this->statCard('revenue', '營收', self::TWD))
                ->column(3, $this->statCard('orders', '訂單數'))
                ->column(3, $this->statCard('average', '平均客單價', self::TWD))
                ->column(3, $this->statCard('customers', '新客戶')))
            ->row(fn (Row $row) => $row
                ->column(8, LineCard::make('weekly-revenue', '每週營收')
                    ->description('近 '.self::WEEKS.' 週，不含已取消的訂單')
                    ->xKey('week')->xType('time')
                    ->series([['key' => 'revenue', 'label' => '營收']])
                    ->area()
                    ->valueFormat(self::TWD)
                    // Matches the 訂單狀態 card beside it.
                    ->height(420)
                    ->data(fn () => $this->weeklyRevenue()))
                ->column(4, DonutCard::make('order-status', '訂單狀態')
                    ->description('全部 '.Order::query()->count().' 筆訂單')
                    ->centerLabel('筆訂單')
                    ->data(fn () => array_map(fn (string $status) => [
                        'label' => Order::STATUS_LABELS[$status],
                        'value' => $this->orders()->where('status', $status)->count(),
                    ], Order::STATUSES))))
            ->row(fn (Row $row) => $row
                ->column(8, BarCard::make('category-revenue', '分類營收')
                    ->description('全部期間，不含已取消的訂單')
                    ->categoryKey('category')
                    // Horizontal bars label six categories at any width.
                    ->orientation('horizontal')
                    ->series([['key' => 'revenue', 'label' => '營收']])
                    ->valueFormat(self::TWD)
                    ->data(fn () => array_map(fn (string $category) => [
                        'category' => $category,
                        'revenue' => $this->paid()->where('category', $category)->sum('amount'),
                    ], Order::CATEGORIES)))
                ->column(4,
                    Card::make('待處理訂單', Text::make(sprintf('%d 筆待付款或待出貨。', Order::query()->whereIn('status', ['pending', 'paid'])->count()))),
                    Card::make('歡迎使用 Brume', Text::make('這是 workbench 的示範後台。左側選單有「訂單」列表、「元件展示」、「指標卡」、「自訂頁面」和「系統管理 → 管理員」。')),
                    // A stored setting (系統管理 → 設定 → 商店), read the way a project reads its own.
                    Callout::make('客服電話：'.Brume::setting('shop.phone', '未設定'), '商店'),
                ));
    }

    /** Every order, oldest first, read once. */
    private function orders(): Collection
    {
        return $this->orders ??= Order::query()->oldest()->get(['customer', 'amount', 'status', 'category', 'created_at']);
    }

    /** @return Collection<int, Order> */
    private function paid(): Collection
    {
        return $this->orders()->where('status', '!=', 'cancelled');
    }

    /** Report up to the newest order rather than today, so the seeded demo never goes stale. */
    private function latest(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->orders()->last()?->created_at ?? 'now');
    }

    /**
     * A stat card for $latest's month: the figure, the change vs the month before and the last MONTHS months as a
     * sparkline.
     *
     * @param  'revenue'|'orders'|'average'|'customers'  $key
     */
    private function statCard(string $key, string $label, ?array $format = null): StatCard
    {
        $card = StatCard::make($key, $label)->data(function () use ($key) {
            $months = $this->months();
            $current = $months[self::MONTHS - 1][$key];
            $previous = $months[self::MONTHS - 2][$key];

            return [
                'value' => $current,
                // No change to show when the month before had nothing.
                ...($previous > 0 ? ['delta' => ['value' => $current / $previous - 1, 'period' => '上月']] : []),
                'trend' => array_column($months, $key),
            ];
        });
        if ($format !== null) {
            $card->format($format);
        }
        $latest = $this->latest();
        $month = $latest->month.' 月';

        return $card->hint(match ($key) {
            'revenue' => $month.'，統計至 '.$latest->format('n/j'),
            'orders' => $month.'，含已取消 '.$this->months()[self::MONTHS - 1]['cancelled'].' 筆',
            'average' => $month.'，不含已取消的訂單',
            'customers' => $month.'第一次下單的客戶',
        });
    }

    /**
     * 營收, 訂單數 (and how many were cancelled), 平均客單價 and 新客戶 per month for the MONTHS months ending with
     * $latest's, oldest first.
     *
     * @return list<array<string, int>>
     */
    private function months(): array
    {
        if ($this->months !== null) {
            return $this->months;
        }
        $orders = $this->orders();
        $latest = $this->latest();
        $firstOrderAt = $orders->groupBy('customer')->map(fn (Collection $own) => $own->first()->created_at);

        return $this->months = array_map(function (int $back) use ($orders, $latest, $firstOrderAt) {
            $month = $latest->startOfMonth()->subMonths($back);
            $inMonth = $orders->filter(fn (Order $order) => $order->created_at->isSameMonth($month));
            $paid = $inMonth->where('status', '!=', 'cancelled');
            $revenue = (int) $paid->sum('amount');

            return [
                'revenue' => $revenue,
                'orders' => $inMonth->count(),
                'cancelled' => $inMonth->count() - $paid->count(),
                'average' => $paid->isEmpty() ? 0 : (int) round($revenue / $paid->count()),
                'customers' => $firstOrderAt->filter(fn ($at) => $at->isSameMonth($month))->count(),
            ];
        }, range(self::MONTHS - 1, 0));
    }

    /**
     * Revenue per week (Monday start) for the WEEKS weeks ending with $latest's week.
     *
     * @return list<array{week: string, revenue: int}>
     */
    private function weeklyRevenue(): array
    {
        $paid = $this->paid();
        $first = $this->latest()->startOfWeek()->subWeeks(self::WEEKS - 1);

        return array_map(function (int $i) use ($first, $paid) {
            $week = $first->addWeeks($i);

            return [
                'week' => $week->toDateString(),
                'revenue' => (int) $paid
                    ->filter(fn (Order $order) => $order->created_at->between($week, $week->endOfWeek()))
                    ->sum('amount'),
            ];
        }, range(0, self::WEEKS - 1));
    }
}
