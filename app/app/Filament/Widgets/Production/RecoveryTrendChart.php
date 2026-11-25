<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Production;

use App\Domain\Production\ProductionMetrics;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class RecoveryTrendChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = 1;

    public function getHeading(): ?string
    {
        return __('Recovery and waste trend (% of paddy)');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $m = new ProductionMetrics($this->filters ?? []);
        $d = $m->daily();

        return [
            'datasets' => [
                ['label' => __('Rice recovery %'), 'data' => $d['rice_pct'], 'borderColor' => '#15803d', 'tension' => 0.3],
                ['label' => __('Waste %'), 'data' => $d['waste_pct'], 'borderColor' => '#dc2626', 'tension' => 0.3],
            ],
            'labels' => $d['labels'],
        ];
    }
}
