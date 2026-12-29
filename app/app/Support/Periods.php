<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/** Ready-made periods for the date filters of lists and reports, in Pakistan dates. */
final class Periods
{
    public const OPTIONS = [
        'today' => 'Today', 'yesterday' => 'Yesterday', 'day_before' => 'Day before yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days',
        'month' => 'This month', 'last_month' => 'Last month', 'custom' => 'Custom dates',
    ];

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable}|null first and last day; null for custom dates or an unknown name */
    public static function range(?string $period): ?array
    {
        $day = CarbonImmutable::now('Asia/Karachi')->startOfDay();

        return match ($period) {
            'today' => [$day, $day],
            'yesterday' => [$day->subDay(), $day->subDay()],
            'day_before' => [$day->subDays(2), $day->subDays(2)],
            '7d' => [$day->subDays(6), $day],
            '30d' => [$day->subDays(29), $day],
            'month' => [$day->startOfMonth(), $day],
            'last_month' => [$day->subMonthNoOverflow()->startOfMonth(), $day->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            default => null,
        };
    }
}
