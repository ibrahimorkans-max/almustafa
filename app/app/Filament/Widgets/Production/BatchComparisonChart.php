<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Production;

use App\Domain\Production\ProductionMetrics;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class BatchComparisonChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = 'full';

    public function getHeading(): ?string
    {
        return __('Production comparison: recovery by batch (%)');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $m = new ProductionMetrics($this->filters ?? []);
        $rows = array_slice($m->batchRows(), -20);

        return [
            'datasets' => [
                ['label' => __('Rice %'), 'data' => array_map(fn ($r) => (float) $r['rice_pct'], $rows), 'backgroundColor' => '#16a34a'],
                ['label' => __('By-products %'), 'data' => array_map(fn ($r) => (float) $r['by_product_pct'], $rows), 'backgroundColor' => '#ca8a04'],
                ['label' => __('Waste %'), 'data' => array_map(fn ($r) => (float) $r['waste_pct'], $rows), 'backgroundColor' => '#dc2626'],
                ['label' => __('Process loss %'), 'data' => array_map(fn ($r) => (float) $r['process_loss_pct'], $rows), 'backgroundColor' => '#6b7280'],
            ],
            'labels' => array_map(fn ($r) => $r['number'], $rows),
        ];
    }
}
