<?php

declare(strict_types=1);

namespace App\Filament\Resources\Production\ProductionBatchResource;

use App\Domain\Production\BatchWorkflow;
use App\Domain\Production\Recovery;
use App\Filament\Resources\Inventory\RequisitionResource;
use App\Filament\Resources\Inventory\StockMovementResource;
use App\Filament\Resources\Production\ProductionBatchResource;
use App\Filament\Support\Units;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionBatchCost;
use App\Models\Production\ProductionBatchLine;
use App\Support\Locales;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Illuminate\Support\HtmlString;

/**
 * The buttons of a batch with approval and posting. Each calls BatchWorkflow, which checks rights,
 * state and maker-checker; $run shows a refused rule as a red message.
 */
final class StagedBatchActions
{
    /**
     * @param  callable(callable, string): void  $run
     * @return list<Action>
     */
    public static function make(callable $run): array
    {
        $can = fn (string $p) => Filament::auth()->user()?->can($p) ?? false;
        $staged = fn (ProductionBatch $b, string ...$s) => $b->isStaged() && in_array($b->status, $s, true);
        $flow = fn () => app(BatchWorkflow::class);
        $godowns = fn () => RequisitionResource::godownOptions();
        $entry = [ProductionBatch::DRAFT, ProductionBatch::APPROVED, ProductionBatch::IN_PROGRESS];
        $lineRows = fn (ProductionBatch $b, string $kind) => $b->lines()->where('kind', $kind)->get()
            ->map(fn (ProductionBatchLine $l) => [
                'product_id' => $l->product_id, 'godown_id' => $l->godown_id, 'lot_id' => $l->lot_id, 'quantity_kg' => (string) $l->quantity_kg,
                'grade' => $l->grade, 'quality_remarks' => $l->quality_remarks, 'note' => $l->note,
            ])->all();

        return [
            Action::make('s_submit')->label(__('Send for approval'))->icon('heroicon-o-paper-airplane')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::DRAFT) && $can('production.log'))
                ->requiresConfirmation()
                ->action(fn (ProductionBatch $b) => $run(fn () => $flow()->submit($b), __('Sent for approval'))),
            Action::make('s_approve')->label(__('Approve batch'))->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::PENDING) && $can('production.approve'))
                ->form([Textarea::make('note')->label(__('Note'))->maxLength(2000)])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->approve($b, $data['note'] ?? null), __('Batch approved'))),
            Action::make('s_reject')->label(__('Reject'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::PENDING) && $can('production.approve'))
                ->form([Textarea::make('note')->label(__('Reason'))->required()->minLength(5)])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->reject($b, $data['note']), __('Batch rejected'))),
            Action::make('s_start')->label(__('Start production'))->icon('heroicon-o-play')->color('primary')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::APPROVED) && $can('production.log'))
                ->requiresConfirmation()
                ->action(fn (ProductionBatch $b) => $run(fn () => $flow()->start($b), __('Production started'))),
            Action::make('s_move')->label(__('Move paddy to the floor'))->icon('heroicon-o-arrows-right-left')->color('gray')
                ->visible(fn (ProductionBatch $b) => $staged($b, ...$entry) && $b->floor_godown_id !== null && $b->floor_godown_id !== $b->source_godown_id && $can('requisition.create'))
                ->url(fn (ProductionBatch $b) => StockMovementResource::getUrl('create')),
            Action::make('s_input')->label(__('Paddy consumed'))->icon('heroicon-o-arrow-down-on-square')
                ->visible(fn (ProductionBatch $b) => $staged($b, ...$entry) && $can('production.log'))
                ->modalWidth('4xl')
                ->modalDescription(__('The paddy actually milled. Nothing leaves stock until the batch is posted. Leave the lot empty to use the oldest lots first.'))
                ->fillForm(fn (ProductionBatch $b) => ['rows' => $lineRows($b, ProductionBatchLine::INPUT) ?: [['product_id' => $b->paddy_product_id, 'godown_id' => $b->floor_godown_id ?? $b->source_godown_id]]])
                ->form(fn (ProductionBatch $b) => [
                    Repeater::make('rows')->label(__('Paddy'))->columns(3)->addActionLabel(__('Add another godown or lot'))->reorderable(false)->schema([
                        Select::make('godown_id')->label(__('From godown / floor'))->required()->options($godowns)->live()
                            ->helperText(fn (Get $get) => ProductionBatchResource::availableText($b->paddy_product_id, $get('godown_id'))),
                        Select::make('lot_id')->label(__('Lot (optional)'))->searchable()
                            ->options(fn (Get $get) => StockMovementResource::lotOptions($b->paddy_product_id, $get('godown_id'))),
                        TextInput::make('quantity_kg')->label(__('Actual paddy (kg)'))->required()->regex(Units::DECIMAL_3),
                        Hidden::make('product_id')->default($b->paddy_product_id),
                    ]),
                ])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->setLines($b, ProductionBatchLine::INPUT,
                    array_map(fn (array $r) => $r + ['product_id' => $b->paddy_product_id], array_values((array) ($data['rows'] ?? [])))), __('Paddy saved'))),
            Action::make('s_output')->label(__('Production output'))->icon('heroicon-o-squares-plus')->color('success')
                ->visible(fn (ProductionBatch $b) => $staged($b, ...$entry) && $can('production.log'))
                ->modalWidth('6xl')
                ->modalDescription(__('Every product that came off the line: rice, short green, broken, bran, husk, dust … Add as many rows as needed. Each goes into its default godown unless an approver changes it.'))
                ->fillForm(fn (ProductionBatch $b) => ['rows' => $lineRows($b, ProductionBatchLine::OUTPUT) ?: [[]]])
                ->form(fn (ProductionBatch $b) => [
                    Repeater::make('rows')->label(__('Outputs'))->columns(6)->addActionLabel(__('Add product'))->reorderable(false)->live()->schema([
                        Select::make('product_id')->label(__('Product'))->required()->searchable()->live()->columnSpan(2)
                            ->options(fn () => Product::query()->whereIn('category', Product::OUTPUT_CATEGORIES)->where('status', 'active')->orderBy('name')->get()
                                ->mapWithKeys(fn (Product $p) => [$p->id => $p->name.' — '.__(Product::CATEGORY_LABELS[$p->category] ?? $p->category)]))
                            ->afterStateUpdated(fn (?string $state, Set $set) => $set('godown_id', Product::query()->whereKey($state)->value('default_godown_id'))),
                        Select::make('godown_id')->label(__('Destination godown'))->options($godowns)->searchable()
                            ->disabled(fn (Get $get) => ! $can('production.approve') && Product::query()->whereKey($get('product_id'))->value('default_godown_id') !== null)
                            ->dehydrated()
                            ->helperText(fn (Get $get) => Product::query()->whereKey($get('product_id'))->value('is_stock_item') === false ? __('Not kept in stock') : null),
                        TextInput::make('quantity_kg')->label(__('Quantity (kg)'))->required()->regex(Units::DECIMAL_3)->live(onBlur: true),
                        TextInput::make('grade')->label(__('Production grade'))->maxLength(40),
                        TextInput::make('quality_remarks')->label(__('Quality remarks'))->maxLength(500),
                    ]),
                    Placeholder::make('totals')->label(__('Totals'))->content(fn (Get $get) => self::totals($b, (array) $get('rows'))),
                ])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->setLines($b, ProductionBatchLine::OUTPUT, array_values((array) ($data['rows'] ?? []))), __('Outputs saved'))),
            Action::make('s_moisture')->label(__('Moisture loss'))->icon('heroicon-o-sun')->color('gray')
                ->visible(fn (ProductionBatch $b) => $staged($b, ...$entry) && $can('production.log'))
                ->modalDescription(__('Weight lost in drying, measured. It is kept apart from waste and from the unexplained process loss. Empty: none.'))
                ->fillForm(fn (ProductionBatch $b) => ['kg' => $b->lines()->where('kind', ProductionBatchLine::MOISTURE_LOSS)->value('quantity_kg'),
                    'note' => $b->lines()->where('kind', ProductionBatchLine::MOISTURE_LOSS)->value('note')])
                ->form([TextInput::make('kg')->label(__('Moisture loss (kg)'))->regex(Units::DECIMAL_3), Textarea::make('note')->label(__('How it was measured'))->maxLength(1000)])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->setLines($b, ProductionBatchLine::MOISTURE_LOSS,
                    filled($data['kg'] ?? null) ? [['quantity_kg' => (string) $data['kg'], 'note' => $data['note'] ?? null]] : []), __('Moisture loss saved'))),
            Action::make('s_costs')->label(__('Batch costs'))->icon('heroicon-o-banknotes')->color('gray')
                ->visible(fn (ProductionBatch $b) => $staged($b, ...[...$entry, ProductionBatch::PENDING, ProductionBatch::COMPLETED]) && ($can('production.approve') || $can('production.cost.view')))
                ->modalDescription(__('Labour, electricity, machinery … for this batch, used for its cost per kg. Costing only: pay them as usual.'))
                ->fillForm(fn (ProductionBatch $b) => ['rows' => $b->costs()->get()->map(fn (ProductionBatchCost $c) => ['kind' => $c->kind, 'amount' => bcdiv((string) $c->amount_paise, '100', 2), 'note' => $c->note])->all()])
                ->form([
                    Repeater::make('rows')->label(__('Costs'))->columns(3)->addActionLabel(__('Add cost'))->defaultItems(0)->schema([
                        Select::make('kind')->label(__('Cost'))->required()->options(Locales::options(ProductionBatchCost::KINDS)),
                        TextInput::make('amount')->label(__('Amount (Rs)'))->required()->regex(Units::DECIMAL_2),
                        TextInput::make('note')->label(__('Note'))->maxLength(500),
                    ]),
                ])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->setCosts($b, array_map(fn (array $r) => [
                    'kind' => $r['kind'] ?? null, 'amount_paise' => filled($r['amount'] ?? null) ? Units::rupeesToPaise((string) $r['amount']) : null, 'note' => $r['note'] ?? null,
                ], array_values((array) ($data['rows'] ?? [])))), __('Costs saved'))),
            Action::make('s_complete')->label(__('Production complete'))->icon('heroicon-o-flag')->color('primary')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::IN_PROGRESS) && $can('production.log'))
                ->requiresConfirmation()
                ->modalDescription(__('Inputs and outputs are in. The batch now waits for an approver to post it to stock.'))
                ->action(fn (ProductionBatch $b) => $run(fn () => $flow()->complete($b), __('Batch completed'))),
            Action::make('s_reopen')->label(__('Reopen for corrections'))->icon('heroicon-o-arrow-uturn-left')->color('gray')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::COMPLETED) && $can('production.log'))
                ->action(fn (ProductionBatch $b) => $run(fn () => $flow()->reopen($b), __('Batch reopened'))),
            Action::make('s_post')->label(__('Post to stock'))->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::COMPLETED) && $can('production.approve'))
                ->modalHeading(__('Post the batch to stock'))
                ->modalDescription(fn (ProductionBatch $b) => new HtmlString(e(__('The paddy is consumed and every output is added to its godown, all at once. This cannot be edited afterwards; only reversed.'))
                    .'<br><br>'.e(__('Process loss')).': <b>'.e(app(BatchWorkflow::class)->summary($b)['recovery']['process_loss_kg']).' kg ('.e(app(BatchWorkflow::class)->summary($b)['recovery']['process_loss_pct']).' %)</b>'))
                ->form([Textarea::make('loss_note')->label(__('Reason a loss above the limit is accepted (only needed then)'))->maxLength(2000)])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->post($b, $data['loss_note'] ?? null), __('Batch posted to stock'))),
            Action::make('s_reverse')->label(__('Ask to reverse'))->icon('heroicon-o-arrow-uturn-left')->color('danger')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::POSTED) && $b->reversal_requested_at === null && ($can('production.log') || $can('production.approve')))
                ->modalDescription(__('A second person must approve. The reversal takes the outputs back out of their godowns and returns the paddy; it fails if an output is no longer there.'))
                ->form([Textarea::make('reason')->label(__('Reason'))->required()->minLength(5)])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->requestReversal($b, $data['reason']), __('Reversal sent for approval'))),
            Action::make('s_reverse_ok')->label(__('Approve reversal'))->icon('heroicon-o-check')->color('danger')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::POSTED) && $b->reversal_requested_at !== null && $can('production.approve'))
                ->requiresConfirmation()
                ->modalDescription(fn (ProductionBatch $b) => __('Reason given').': '.$b->reversal_reason)
                ->action(fn (ProductionBatch $b) => $run(fn () => $flow()->approveReversal($b), __('Batch reversed'))),
            Action::make('s_reverse_no')->label(__('Withdraw reversal'))->icon('heroicon-o-x-mark')->color('gray')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::POSTED) && $b->reversal_requested_at !== null)
                ->requiresConfirmation()
                ->action(fn (ProductionBatch $b) => $run(fn () => $flow()->withdrawReversal($b), __('Reversal withdrawn'))),
            Action::make('s_cancel')->label(__('Cancel batch'))->icon('heroicon-o-no-symbol')->color('gray')
                ->visible(fn (ProductionBatch $b) => $staged($b, ProductionBatch::DRAFT, ProductionBatch::PENDING, ProductionBatch::APPROVED, ProductionBatch::IN_PROGRESS, ProductionBatch::COMPLETED)
                    && ($can('production.log') || $can('production.approve')))
                ->form([Textarea::make('note')->label(__('Reason'))->required()->minLength(5)])
                ->action(fn (ProductionBatch $b, array $data) => $run(fn () => $flow()->cancel($b, $data['note']), __('Batch cancelled'))),
        ];
    }

    /** Live totals under the output rows: total output, % of paddy, and the difference from the paddy input. */
    private static function totals(ProductionBatch $b, array $rows): HtmlString
    {
        $input = (string) ($b->lines()->where('kind', ProductionBatchLine::INPUT)->sum('quantity_kg') ?: '0');
        $moisture = (string) ($b->lines()->where('kind', ProductionBatchLine::MOISTURE_LOSS)->sum('quantity_kg') ?: '0');
        $outputs = [];
        $categories = [];
        foreach ($rows as $i => $row) {
            $kg = (string) ($row['quantity_kg'] ?? '');
            if (! preg_match(Units::DECIMAL_3, $kg) || ! filled($row['product_id'] ?? null)) {
                continue;
            }
            $outputs[$i] = $kg;
            $categories[$i] = (string) Product::query()->whereKey($row['product_id'])->value('category');
        }
        $r = Recovery::of(bcadd($input, '0', 3), $outputs, $categories, $moisture);
        $missing = count($rows) - count($outputs);

        return new HtmlString(sprintf(
            '%s: <b>%s kg</b> · %s: %s kg · %s: %s %% · %s: %s %% · %s: %s %% · %s: <b>%s kg (%s %%)</b>%s',
            e(__('Total output')), number_format((float) $r['output_kg'], 3), e(__('Paddy input')), number_format((float) $r['input_kg'], 3),
            e(__('Rice')), $r['rice_pct'], e(__('By-products')), $r['by_product_pct'], e(__('Waste')), $r['waste_pct'],
            e(__('Difference (process loss)')), number_format((float) $r['process_loss_kg'], 3), $r['process_loss_pct'],
            $missing > 0 ? ' · <span style="color:#dc2626">'.e(__(':n row(s) without product or quantity', ['n' => $missing])).'</span>' : '',
        ));
    }
}
