<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Widgets\Production;
use App\Models\Inventory\PaddyLot;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Party;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;

/**
 * Production at a glance: paddy received, available and consumed, rice, short green, by-products and waste
 * produced, recovery and its trend, stock per godown and batch against batch. Every figure is read from
 * the stock ledger and the batches (App\Domain\Production\ProductionMetrics).
 */
class ProductionDashboardPage extends BaseDashboard
{
    use HasFiltersForm;
    use TranslatesLabels;

    protected static string $routePath = 'production-dashboard';

    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?string $navigationGroup = 'Stock & production';

    protected static ?string $navigationLabel = 'Production dashboard';

    protected static ?string $title = 'Production dashboard';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('production.view');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function filtersForm(Form $form): Form
    {
        return $form->schema([
            DatePicker::make('from')->label(__('From'))->default(now('Asia/Karachi')->subDays(29)->toDateString())->maxDate(now()->addDay()),
            DatePicker::make('to')->label(__('To'))->default(now('Asia/Karachi')->toDateString()),
            Select::make('godown_id')->label(__('Godown'))->searchable()
                ->options(fn () => Godown::query()->where('is_system', false)->orderBy('code')->pluck('name', 'id')),
            Select::make('product_id')->label(__('Product'))->searchable()
                ->options(fn () => Product::query()->whereIn('category', ['paddy', ...Product::OUTPUT_CATEGORIES])->orderBy('name')->pluck('name', 'id')),
            Select::make('batch_id')->label(__('Production batch'))->searchable()
                ->options(fn () => ProductionBatch::query()->orderByDesc('opened_at')->limit(300)->pluck('number', 'id')),
            Select::make('supplier_id')->label(__('Supplier'))->searchable()
                ->options(fn () => Party::query()->whereIn('id', PaddyLot::query()->whereNotNull('party_id')->select('party_id'))->orderBy('name')->pluck('name', 'id')),
        ])->columns(['md' => 3, 'xl' => 6]);
    }

    public function getWidgets(): array
    {
        return [
            Production\ProductionKpis::class,
            Production\DailyProductionChart::class,
            Production\RecoveryTrendChart::class,
            Production\ProductWiseChart::class,
            Production\GodownStockChart::class,
            Production\BatchComparisonChart::class,
        ];
    }

    public function getColumns(): int|string|array
    {
        return ['md' => 2, 'xl' => 2];
    }
}
