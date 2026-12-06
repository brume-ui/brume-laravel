<?php

namespace Workbench\App\Metrics;

use Carbon\CarbonImmutable;
use Workbench\App\Models\Order;

/**
 * The 統計區間 of the 指標卡 demo (MetricsShowcaseController, NewCustomersCard). A range is that many whole calendar
 * days ending on the day of the newest order (not today, so the seeded demo never goes stale): 近 7 天 is that day and
 * the six before it. Whole days, so the daily points of 營收走勢 cover exactly what the stat cards count.
 */
final class DemoRanges
{
    /** @var array<string, string> range value (days) => label */
    public const RANGES = ['7' => '近 7 天', '30' => '近 30 天', '365' => '近一年'];

    /**
     * [from, until) of $range, from included, until excluded (midnight after the newest order's day); $before = 1 is
     * the range just before it, and so on.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function window(?string $range, int $before = 0): array
    {
        $days = (int) $range;
        $until = self::newest()->startOfDay()->addDay()->subDays($days * $before);

        return [$until->subDays($days), $until];
    }

    /** When the newest order was placed. */
    public static function newest(): CarbonImmutable
    {
        return CarbonImmutable::parse(Order::query()->max('created_at') ?? 'now');
    }
}
