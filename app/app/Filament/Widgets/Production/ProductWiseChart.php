<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Production;

use App\Domain\Production\ProductionMetrics;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class ProductWiseChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?string $pollingInterval = null;

    protected static ?string $maxHeight = '280px';

    protected int|string|array $columnSpan = 1;

    public function getHeading(): ?string
    {
        return __('Product-wise production (kg)');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $m = new ProductionMetrics($this->filters ?? []);
        $p = $m->byProduct();

        return [
            'datasets' => [['label' => __('Produced (kg)'), 'data' => array_values($p), 'backgroundColor' => '#16a34a']],
            'labels' => array_keys($p),
        ];
    }
}
