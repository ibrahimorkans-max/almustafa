<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Production;

use App\Domain\Production\ProductionMetrics;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProductionKpis extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $pollingInterval = null;

    protected function getColumns(): int
    {
        return 5;
    }

    protected function getStats(): array
    {
        $k = (new ProductionMetrics($this->filters ?? []))->kpis();
        $kg = fn (?string $v) => $v === null ? '—' : number_format((float) $v).' kg';
        $md = fn (?string $v) => $v === null ? null : number_format((float) $v / 40, 1).' '.__('maund');

        return array_values(array_filter([
            Stat::make(__('Paddy received'), $kg($k['paddy_received_kg']))->description($md($k['paddy_received_kg']))->icon('heroicon-o-truck'),
            Stat::make(__('Paddy available'), $kg($k['paddy_available_kg']))->description(__('in godowns now'))->icon('heroicon-o-cube'),
            Stat::make(__('Paddy consumed'), $kg($k['paddy_consumed_kg']))->description($md($k['paddy_consumed_kg']))->icon('heroicon-o-arrow-down-on-square'),
            Stat::make(__('Rice produced'), $kg($k['rice_kg']))->description($md($k['rice_kg']))->color('success')->icon('heroicon-o-sparkles'),
            $k['short_green_kg'] !== null ? Stat::make(__('Short green produced'), $kg($k['short_green_kg']))->icon('heroicon-o-sparkles') : null,
            Stat::make(__('By-products produced'), $kg($k['by_product_kg']))->description(__('bran, husk, broken …'))->icon('heroicon-o-squares-2x2'),
            Stat::make(__('Waste'), $kg($k['waste_kg']))->color('warning')->icon('heroicon-o-trash'),
            Stat::make(__('Average rice recovery'), $k['avg_rice_recovery_pct'].' %')->description(__('rice ÷ paddy consumed'))->color('success'),
            Stat::make(__('Production batches'), number_format($k['batches']))->icon('heroicon-o-cog-6-tooth'),
            Stat::make(__('Pending batches'), number_format($k['pending_batches']))->description(__('not yet posted or closed'))
                ->color($k['pending_batches'] > 0 ? 'warning' : 'gray')->icon('heroicon-o-clock'),
        ]));
    }
}
