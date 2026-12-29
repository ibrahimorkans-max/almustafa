<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Support\Locales;
use App\Support\Periods;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Set;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The date filter of a list: today, yesterday, the day before … or custom dates. The list's Print button prints what
 * the filter shows, with the dates on the paper.
 */
final class PeriodFilter
{
    /**
     * @param  string|Closure(Builder, CarbonImmutable|null, CarbonImmutable|null): mixed  $column  a date column, or how to narrow the query
     * @param  bool  $moment  the column is a date and time kept in UTC
     */
    public static function make(string|Closure $column, bool $moment = false): Filter
    {
        return Filter::make('dates')->form([
            Select::make('period')->label(__('Date'))->options(Locales::options(Periods::OPTIONS))->placeholder(__('All dates'))->live()
                ->afterStateUpdated(function (?string $state, Set $set): void {
                    if ($state !== 'custom') {
                        [$from, $to] = Periods::range($state) ?? [null, null];
                        $set('from', $from?->toDateString());
                        $set('to', $to?->toDateString());
                    }
                }),
            DatePicker::make('from')->label(__('From'))->live()->afterStateUpdated(fn (Set $set) => $set('period', 'custom')),
            DatePicker::make('to')->label(__('To'))->live()->afterStateUpdated(fn (Set $set) => $set('period', 'custom')),
        ])
            ->query(function (Builder $query, array $data) use ($column, $moment): void {
                [$from, $to] = self::range($data);
                if ($from === null && $to === null) {
                    return;
                }
                if ($column instanceof Closure) {
                    $column($query, $from, $to);

                    return;
                }
                $query->when($from, fn (Builder $q) => $q->where($column, '>=', $moment ? $from->utc() : $from->toDateString()))
                    ->when($to, fn (Builder $q) => $q->where($column, '<', $moment ? $to->addDay()->utc() : $to->addDay()->toDateString()));
            })
            ->indicateUsing(function (array $data): ?string {
                [$from, $to] = self::range($data);

                return match (true) {
                    $from === null && $to === null => null,
                    $from !== null && $to !== null && $from->equalTo($to) => __('Date').': '.$from->format('d M Y'),
                    default => __('Date').': '.($from?->format('d M Y') ?? '…').' – '.($to?->format('d M Y') ?? '…'),
                };
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private static function range(array $data): array
    {
        $ready = Periods::range($data['period'] ?? null);
        if ($ready !== null) {
            return $ready;
        }
        $day = fn (mixed $d) => filled($d) ? CarbonImmutable::parse((string) $d, 'Asia/Karachi')->startOfDay() : null;
        [$from, $to] = [$day($data['from'] ?? null), $day($data['to'] ?? null)];

        return $from !== null && $to !== null && $from->greaterThan($to) ? [$to, $from] : [$from, $to];
    }
}
