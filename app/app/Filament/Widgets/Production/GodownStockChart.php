<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Production;

use App\Domain\Production\ProductionMetrics;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class GodownStockChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = 1;

    public function getHeading(): ?string
    {
        return __('Godown-wise stock now (kg)');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $m = new ProductionMetrics($this->filters ?? []);
        $g = $m->godownStock();

        return [
            'datasets' => [['label' => __('In stock (kg)'), 'data' => array_values($g), 'backgroundColor' => '#0369a1']],
            'labels' => array_keys($g),
        ];
    }
}
