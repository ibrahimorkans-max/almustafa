<?php

declare(strict_types=1);

namespace App\Filament\Resources\Production\ProductionBatchResource\Pages;

use App\Domain\Production\ProductionService;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\RequisitionResource;
use App\Filament\Resources\Production\ProductionBatchResource;
use App\Filament\Resources\Production\ProductionBatchResource\StagedBatchActions;
use App\Filament\Support\MillingWeights;
use App\Filament\Support\PrintButton;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RunsDomainActions;
use App\Filament\Support\Units;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionLog;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;

/**
 * Hourly logging for a batch. Each log moves stock at once; a mistake is corrected with a
 * reversing log and a reason. Closing freezes the yield.
 */
class ViewProductionBatch extends ViewRecord
{
    use RunsDomainActions;
    use TranslatesLabels;

    protected static string $resource = ProductionBatchResource::class;

    protected function getHeaderActions(): array
    {
        $can = fn (string $p) => Filament::auth()->user()?->can($p) ?? false;
        $open = fn (ProductionBatch $b) => $b->isOpen();
        $godowns = fn () => RequisitionResource::godownOptions();
        $period = [
            DateTimePicker::make('period_start')->label(__('From'))->seconds(false)->required()->default(now()->subHour()->startOfHour()),
            DateTimePicker::make('period_end')->label(__('To'))->seconds(false)->required()->default(now()->startOfHour())->after('period_start'),
        ];
        $service = fn () => app(ProductionService::class);
        $at = fn (array $data, string $key) => CarbonImmutable::parse($data[$key]);

        return [
            PrintButton::header('batch'),
            ...StagedBatchActions::make(fn (callable $cb, string $ok) => $this->runDomain($cb, $ok)),
            Action::make('input')->label(__('Log paddy fed'))->icon('heroicon-o-arrow-down-on-square')
                ->visible(fn (ProductionBatch $b) => $open($b) && $can('production.log'))
                ->modalDescription(__('Takes the paddy out of the godown now. For stores-controlled issue use a requisition.'))
                ->form([
                    Select::make('godown_id')->label(__('From godown'))->required()->options($godowns),
                    MillingWeights::help(),
                    Grid::make(4)->schema(MillingWeights::fields()),
                    TextInput::make('quantity_kg')->label(__('Net quantity (kg)'))->required()->regex(Units::DECIMAL_3),
                    ...$period,
                    Textarea::make('note')->maxLength(1000),
                ])
                ->action(fn (ProductionBatch $b, array $data) => $this->runDomain(fn () => $service()->recordInput(
                    $b, Godown::query()->findOrFail($data['godown_id']), (string) $data['quantity_kg'],
                    $at($data, 'period_start'), $at($data, 'period_end'), MillingWeights::note($data, $data['note'] ?? null),
                ), 'Input logged')),
            Action::make('output')->label(__('Log output'))->icon('heroicon-o-arrow-up-on-square')->color('success')
                ->visible(fn (ProductionBatch $b) => $open($b) && $can('production.log'))
                ->form([
                    Select::make('product_id')->label(__('Rice / by-product'))->required()
                        ->options(fn () => Product::query()->whereIn('category', ProductionService::OUTPUT_CATEGORIES)->where('status', 'active')->orderBy('name')->pluck('name', 'id')),
                    Select::make('godown_id')->label(__('Into godown'))->required()->options($godowns),
                    MillingWeights::help(),
                    Grid::make(4)->schema(MillingWeights::fields()),
                    TextInput::make('quantity_kg')->label(__('Net quantity (kg)'))->required()->regex(Units::DECIMAL_3),
                    ...$period,
                    Textarea::make('note')->maxLength(1000),
                ])
                ->action(fn (ProductionBatch $b, array $data) => $this->runDomain(fn () => $service()->recordOutput(
                    $b, Product::query()->findOrFail($data['product_id']), Godown::query()->findOrFail($data['godown_id']), (string) $data['quantity_kg'],
                    $at($data, 'period_start'), $at($data, 'period_end'), MillingWeights::note($data, $data['note'] ?? null),
                ), 'Output logged')),
            Action::make('outputs')->label(__('Log several outputs'))->icon('heroicon-o-squares-plus')->color('success')
                ->visible(fn (ProductionBatch $b) => $open($b) && $can('production.log'))
                ->modalDescription(__('Every product that came off this run (head rice, broken, bran, husk …). All are booked together, or none. What is left of the paddy is the processing loss.'))
                ->modalWidth('4xl')
                ->form([
                    Repeater::make('rows')->label(__('Outputs'))->required()->minItems(1)->defaultItems(4)->columns(3)
                        ->schema([
                            Select::make('product_id')->label(__('Product'))->required()->searchable()
                                ->options(fn () => ProductSelect::options(ProductionService::OUTPUT_CATEGORIES)),
                            Select::make('godown_id')->label(__('Into godown'))->required()->options($godowns),
                            TextInput::make('quantity_kg')->label(__('Net quantity (kg)'))->required()->regex(Units::DECIMAL_3),
                            Grid::make(4)->columnSpanFull()->schema(MillingWeights::fields()),
                        ]),
                    ...$period,
                    Textarea::make('note')->maxLength(1000),
                ])
                ->action(fn (ProductionBatch $b, array $data) => $this->runDomain(fn () => $service()->recordOutputs(
                    $b,
                    array_map(fn (array $r) => [
                        'product' => Product::query()->findOrFail($r['product_id']), 'godown' => Godown::query()->findOrFail($r['godown_id']),
                        'quantity_kg' => (string) $r['quantity_kg'],
                    ], array_values((array) $data['rows'])),
                    $at($data, 'period_start'), $at($data, 'period_end'), $data['note'] ?? null,
                ), 'Outputs logged')),
            Action::make('correct')->label(__('Correct a log'))->icon('heroicon-o-arrow-uturn-left')->color('warning')
                ->visible(fn (ProductionBatch $b) => $open($b) && $can('production.log'))
                ->modalDescription(__('Adds a reversing log and moves the stock back. The original stays on record.'))
                ->form([
                    Select::make('log_id')->label(__('Log to reverse'))->required()
                        ->options(fn (ProductionBatch $record) => ProductionLog::query()->where('batch_id', $record->id)->whereNull('reverses_id')
                            ->whereNotIn('id', ProductionLog::query()->where('batch_id', $record->id)->whereNotNull('reverses_id')->select('reverses_id'))
                            ->with('product')->orderByDesc('period_start')->get()
                            ->mapWithKeys(fn (ProductionLog $l) => [$l->id => "{$l->period_start->format('d M H:i')} · {$l->kind} · {$l->product->name} · {$l->quantity_kg} kg"])),
                    Textarea::make('reason')->required()->minLength(5)->maxLength(1000),
                ])
                ->action(fn (array $data) => $this->runDomain(
                    fn () => $service()->reverse(ProductionLog::query()->findOrFail($data['log_id']), $data['reason']),
                    'Log corrected',
                )),
            Action::make('close')->label(__('Close batch'))->icon('heroicon-o-lock-closed')->color('danger')
                ->visible(fn (ProductionBatch $b) => $open($b) && $can('batch.manage'))
                ->requiresConfirmation()
                ->modalDescription(__('Freezes the yield against the outturn standards. No more logs can be added.'))
                ->form([Textarea::make('notes')->maxLength(2000)])
                ->action(fn (ProductionBatch $b, array $data) => $this->runDomain(fn () => $service()->close($b, $data['notes'] ?? null), 'Batch closed')),
        ];
    }
}
