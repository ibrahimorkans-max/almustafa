<?php

declare(strict_types=1);

namespace App\Filament\Resources\Production\ProductionBatchResource;

use App\Domain\Inventory\PaddyLots;
use App\Domain\Production\BatchCosting;
use App\Domain\Production\BatchWorkflow;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionBatchCost;
use App\Models\Production\ProductionBatchLine;
use App\Support\Values\Money;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;

/** What the batch page shows for a batch with approval and posting: its lines, weight account, lots and cost. */
final class StagedBatchSections
{
    /** @return list<Section> */
    public static function make(): array
    {
        $staged = fn (ProductionBatch $record) => $record->isStaged();
        $sum = fn (ProductionBatch $record) => app(BatchWorkflow::class)->summary($record);
        $kg = fn (?string $v) => $v === null ? '—' : number_format((float) $v, 3).' kg';
        $lines = fn (ProductionBatch $record, string $kind) => $record->lines()->with(['product', 'godown', 'lot'])->where('kind', $kind)->get()
            ->map(fn (ProductionBatchLine $l) => [
                'product' => $l->product?->name ?? __('Moisture lost in drying'),
                'category' => $l->product ? __(Product::CATEGORY_LABELS[$l->product->category] ?? $l->product->category) : '',
                'godown' => $l->godown?->name ?? ($kind === ProductionBatchLine::OUTPUT ? __('Not kept in stock') : '—'),
                'lot' => $l->lot?->number ?? ($kind === ProductionBatchLine::INPUT ? __('Oldest first') : ''),
                'kg' => (string) $l->quantity_kg,
                'grade' => $l->grade,
                'remarks' => trim(($l->quality_remarks ?? '').' '.($l->note ?? '')) ?: null,
            ])->all();

        return [
            Section::make(__('Weight account'))->visible($staged)
                ->description(__('Paddy input = rice + by-products + waste + moisture loss + process loss. Process loss never becomes stock.'))
                ->columns(5)->schema([
                    TextEntry::make('w_input')->label(__('Paddy input'))->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['input_kg'])),
                    TextEntry::make('w_rice')->label(__('Rice output'))->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['rice_kg']).' ('.$sum($r)['recovery']['rice_pct'].' %)'),
                    TextEntry::make('w_by')->label(__('By-product output'))->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['by_product_kg']).' ('.$sum($r)['recovery']['by_product_pct'].' %)'),
                    TextEntry::make('w_waste')->label(__('Waste'))->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['waste_kg']).' ('.$sum($r)['recovery']['waste_pct'].' %)'),
                    TextEntry::make('w_moist')->label(__('Moisture loss'))->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['moisture_kg']).' ('.$sum($r)['recovery']['moisture_pct'].' %)'),
                    TextEntry::make('w_accounted')->label(__('Total accounted weight'))->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['accounted_kg'])),
                    TextEntry::make('w_loss')->label(__('Process loss (weight difference)'))->weight('bold')
                        ->color(fn (ProductionBatch $r) => $sum($r)['recovery']['process_loss_bp'] > (int) config('ricemill.inventory.unaccounted_loss_bp') ? 'danger' : null)
                        ->state(fn (ProductionBatch $r) => $kg($sum($r)['recovery']['process_loss_kg']).' ('.$sum($r)['recovery']['process_loss_pct'].' %)'),
                    TextEntry::make('w_rice_rec')->label(__('Rice recovery'))->state(fn (ProductionBatch $r) => $sum($r)['recovery']['rice_pct'].' %'),
                    TextEntry::make('w_total_rec')->label(__('Total recovery'))->state(fn (ProductionBatch $r) => $sum($r)['recovery']['total_recovery_pct'].' %')
                        ->helperText(__('Rice + by-products + recoverable waste')),
                    TextEntry::make('w_planned')->label(__('Planned paddy'))->state(fn (ProductionBatch $r) => $kg($r->planned_kg)),
                ]),
            Section::make(__('Paddy consumed'))->visible($staged)->collapsible()->schema([
                RepeatableEntry::make('input_lines')->hiddenLabel()->columns(4)->state(fn (ProductionBatch $r) => $lines($r, ProductionBatchLine::INPUT))
                    ->schema([
                        TextEntry::make('product')->label(__('Paddy')), TextEntry::make('godown')->label(__('From godown')),
                        TextEntry::make('lot')->label(__('Lot')), TextEntry::make('kg')->label('kg')->fontFamily('mono'),
                    ]),
            ]),
            Section::make(__('Production output'))->visible($staged)->collapsible()->schema([
                RepeatableEntry::make('output_lines')->hiddenLabel()->columns(6)->state(fn (ProductionBatch $r) => $lines($r, ProductionBatchLine::OUTPUT))
                    ->schema([
                        TextEntry::make('product')->label(__('Product')), TextEntry::make('category')->label(__('Category'))->badge()->color('gray'),
                        TextEntry::make('godown')->label(__('Into godown')), TextEntry::make('kg')->label('kg')->fontFamily('mono'),
                        TextEntry::make('grade')->label(__('Grade'))->placeholder('—'), TextEntry::make('remarks')->label(__('Quality remarks'))->placeholder('—'),
                    ]),
            ]),
            Section::make(__('Paddy lots milled'))->visible(fn (ProductionBatch $r) => $r->isFinal() || $r->status === ProductionBatch::REVERSED)->collapsible()->collapsed()->schema([
                RepeatableEntry::make('lots')->hiddenLabel()->columns(2)->state(fn (ProductionBatch $r) => app(PaddyLots::class)->ofBatch($r))
                    ->schema([TextEntry::make('number')->label(__('Lot')), TextEntry::make('kg')->label('kg')->fontFamily('mono')]),
            ]),
            Section::make(__('Production cost'))->collapsible()->collapsed()
                ->visible(fn () => Filament::auth()->user()?->can('production.cost.view') ?? false)
                ->description(__('Paddy at its average cost plus the costs below; by-products and waste at their value per kg; the rest over the rice.'))
                ->columns(4)->schema([
                    TextEntry::make('c_paddy')->label(__('Paddy cost'))->state(fn (ProductionBatch $r) => Money::paise(app(BatchCosting::class)->of($r)['paddy_paise'])->format()),
                    TextEntry::make('c_other')->label(__('Other costs'))->state(fn (ProductionBatch $r) => Money::paise(app(BatchCosting::class)->of($r)['other_paise'])->format()),
                    TextEntry::make('c_total')->label(__('Total production cost'))->weight('bold')->state(fn (ProductionBatch $r) => Money::paise(app(BatchCosting::class)->of($r)['total_paise'])->format()),
                    TextEntry::make('c_rice')->label(__('Cost per kg of rice'))->state(fn (ProductionBatch $r) => 'Rs '.number_format((float) app(BatchCosting::class)->of($r)['rice_paise_per_kg'] / 100, 2)),
                    TextEntry::make('c_kinds')->label(__('Costs entered'))->columnSpanFull()
                        ->state(fn (ProductionBatch $r) => collect(app(BatchCosting::class)->of($r)['costs'])->map(fn (int $p, string $k) => __(ProductionBatchCost::KINDS[$k] ?? $k).': '.Money::paise($p)->format())->implode(' · ') ?: '—'),
                    RepeatableEntry::make('cost_rows')->label(__('Cost per kg of each output'))->columnSpanFull()->columns(4)
                        ->state(fn (ProductionBatch $r) => array_map(fn (array $x) => $x + ['per_kg' => 'Rs '.number_format((float) $x['paise_per_kg'] / 100, 2), 'total' => Money::paise($x['total_paise'])->format()],
                            app(BatchCosting::class)->of($r)['rows']))
                        ->schema([
                            TextEntry::make('product')->label(__('Product')), TextEntry::make('kg')->label('kg')->fontFamily('mono'),
                            TextEntry::make('per_kg')->label(__('Cost per kg')), TextEntry::make('total')->label(__('Cost')),
                        ]),
                ]),
        ];
    }
}
