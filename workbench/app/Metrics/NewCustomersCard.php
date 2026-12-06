<?php

namespace Workbench\App\Metrics;

use Brume\Metrics\StatCard;
use Carbon\CarbonImmutable;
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

    protected array $ranges = DemoRanges::RANGES;

    protected ?string $defaultRange = '7';

    protected ?string $hint = '第一次下單落在區間內的客戶';

    protected function resolve(?string $range): mixed
    {
        $firstOrders = Order::query()->selectRaw('customer, min(created_at) as first_at')->groupBy('customer')->pluck('first_at')
            ->map(fn (string $at) => CarbonImmutable::parse($at));
        $count = function (int $before) use ($firstOrders, $range): int {
            [$from, $until] = DemoRanges::window($range, $before);

            return $firstOrders->filter(fn (CarbonImmutable $at) => $at->gte($from) && $at->lt($until))->count();
        };
        $current = $count(0);
        $previous = $count(1);

        return StatCard::values(value: $current, delta: $previous > 0 ? $current / $previous - 1 : null);
    }
}
