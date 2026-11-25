<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Production;

use App\Domain\Production\ProductionMetrics;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class DailyProductionChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = 1;

    public function getHeading(): ?string
    {
        return __('Daily paddy consumption and rice production');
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
                ['label' => __('Paddy consumed (kg)'), 'data' => $d['consumed'], 'borderColor' => '#b45309', 'backgroundColor' => 'rgba(180,83,9,.15)', 'fill' => true, 'tension' => 0.3],
                ['label' => __('Rice produced (kg)'), 'data' => $d['rice'], 'borderColor' => '#15803d', 'backgroundColor' => 'rgba(21,128,61,.15)', 'fill' => true, 'tension' => 0.3],
            ],
            'labels' => $d['labels'],
        ];
    }
}
