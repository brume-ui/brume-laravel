<?php

namespace Workbench\App\Metrics;

use Brume\Metrics\StatCard;
use Workbench\App\Http\Controllers\MetricsShowcaseController;
use Workbench\App\Models\Order;

/**
 * 新客戶 on the 指標卡 page, written as a class (README, "Class-based cards"): the key, the title and the ranges are
 * properties, the data is resolve(). Customers whose first order falls in the range, with the change vs the range
 * before it.
 */
class NewCustomersCard extends StatCard
{
    protected string $key = 'new-customers';

    protected string $title = '新客戶';

    protected array $ranges = MetricsShowcaseController::RANGES;

    protected ?string $defaultRange = '7';

    protected ?string $hint = '第一次下單落在區間內的客戶';

    protected function resolve(?string $range): mixed
    {
        [$from, $to] = MetricsShowcaseController::window($range);
        $firstOrders = Order::query()->selectRaw('customer, min(created_at) as first_at')->groupBy('customer')->pluck('first_at');
        $count = fn ($start, $end) => $firstOrders->filter(fn (string $at) => $at > $start && $at <= $end)->count();
        $current = $count($from->toDateTimeString(), $to->toDateTimeString());
        $previous = $count($from->subDays((int) $range)->toDateTimeString(), $from->toDateTimeString());

        return StatCard::values(value: $current, delta: $previous > 0 ? $current / $previous - 1 : null);
    }
}
