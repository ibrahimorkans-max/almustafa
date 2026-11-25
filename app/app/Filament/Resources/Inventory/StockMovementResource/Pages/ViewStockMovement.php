<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory\StockMovementResource\Pages;

use App\Domain\Inventory\StockMovements;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\StockMovementResource;
use App\Filament\Support\PrintButton;
use App\Filament\Support\RunsDomainActions;
use App\Filament\Support\Units;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;

/** Each step of a stock movement is a button here; the domain service checks who may do what. */
class ViewStockMovement extends ViewRecord
{
    use RunsDomainActions;
    use TranslatesLabels;

    protected static string $resource = StockMovementResource::class;

    protected function getHeaderActions(): array
    {
        $can = fn (string $p) => Filament::auth()->user()?->can($p) ?? false;
        $is = fn (StockMovement $m, string ...$s) => in_array($m->status, $s, true);
        $svc = fn () => app(StockMovements::class);

        return [
            PrintButton::header('stock_movement'),
            Action::make('edit')->label(__('Edit'))->icon('heroicon-o-pencil-square')->color('gray')
                ->visible(fn (StockMovement $m) => $m->isEditable() && $can('requisition.create'))
                ->url(fn (StockMovement $m) => StockMovementResource::getUrl('edit', ['record' => $m])),
            Action::make('submit')->label(__('Send for approval'))->icon('heroicon-o-paper-airplane')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::DRAFT) && $can('requisition.create'))
                ->requiresConfirmation()
                ->action(fn (StockMovement $m) => $this->runDomain(fn () => $svc()->submit($m), __('Sent for approval'))),
            Action::make('approve')->label(__('Approve'))->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::PENDING) && $can('requisition.approve'))
                ->modalDescription(__('The quantities are reserved in the source godown until dispatched.'))
                ->form([Textarea::make('note')->label(__('Note'))->maxLength(2000)])
                ->action(fn (StockMovement $m, array $data) => $this->runDomain(fn () => $svc()->approve($m, $data['note'] ?? null), __('Approved'))),
            Action::make('reject')->label(__('Reject'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::PENDING) && $can('requisition.approve'))
                ->form([Textarea::make('note')->label(__('Reason'))->required()->minLength(5)->maxLength(2000)])
                ->action(fn (StockMovement $m, array $data) => $this->runDomain(fn () => $svc()->reject($m, $data['note']), __('Rejected'))),
            Action::make('dispatch')->label(__('Dispatch'))->icon('heroicon-o-truck')->color('primary')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::APPROVED) && $can('requisition.create'))
                ->modalDescription(__('The stock leaves the source godown now and is in transit until received. Send less than approved if less was loaded.'))
                ->fillForm(fn (StockMovement $m) => ['items' => $m->items->mapWithKeys(fn (StockMovementItem $i) => [$i->id => ['kg' => (string) $i->quantity_kg]])->all()])
                ->form(fn (StockMovement $m) => [
                    Grid::make(2)->schema($m->items->flatMap(fn (StockMovementItem $i) => [
                        Placeholder::make("label_{$i->id}")->label($i->product->name.($i->lot ? ' · '.$i->lot->number : ''))
                            ->content(__('Approved').': '.$i->quantity_kg.' kg'),
                        TextInput::make("items.{$i->id}.kg")->label(__('Dispatched (kg)'))->required()->regex(Units::DECIMAL_3),
                    ])->all()),
                    Textarea::make('note')->label(__('Dispatch note (vehicle, driver …)'))->maxLength(1000),
                ])
                ->action(fn (StockMovement $m, array $data) => $this->runDomain(fn () => $svc()->dispatch($m,
                    collect((array) ($data['items'] ?? []))->map(fn ($r) => (string) ($r['kg'] ?? '0'))->all(), $data['note'] ?? null), __('Dispatched'))),
            Action::make('receive')->label(__('Receive'))->icon('heroicon-o-inbox-arrow-down')->color('success')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::DISPATCHED, StockMovement::PARTIAL) && $can('requisition.create'))
                ->modalDescription(__('Enter what actually arrived. Good stock goes into the destination; damaged stock stays in transit for an approver to decide. You can receive in several goes.'))
                ->fillForm(fn (StockMovement $m) => ['items' => $m->items->mapWithKeys(fn (StockMovementItem $i) => [$i->id => ['received_kg' => $i->onTheRoadKg(), 'damaged_kg' => '0']])->all()])
                ->form(fn (StockMovement $m) => [
                    Grid::make(3)->schema($m->items->flatMap(fn (StockMovementItem $i) => [
                        Placeholder::make("label_{$i->id}")->label($i->product->name.($i->lot ? ' · '.$i->lot->number : ''))
                            ->content(__('On the road').': '.$i->onTheRoadKg().' kg'),
                        TextInput::make("items.{$i->id}.received_kg")->label(__('Received in good order (kg)'))->regex(Units::DECIMAL_3),
                        TextInput::make("items.{$i->id}.damaged_kg")->label(__('Arrived damaged (kg)'))->regex(Units::DECIMAL_3),
                    ])->all()),
                    Textarea::make('note')->label(__('Note'))->maxLength(1000),
                ])
                ->action(fn (StockMovement $m, array $data) => $this->runDomain(fn () => $svc()->receive($m, (array) ($data['items'] ?? []), $data['note'] ?? null), __('Received'))),
            Action::make('close')->label(__('Close receiving'))->icon('heroicon-o-lock-closed')->color('warning')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::DISPATCHED, StockMovement::PARTIAL) && $can('requisition.create'))
                ->requiresConfirmation()
                ->modalDescription(__('Nothing more will arrive. What is still on the road is recorded as short and stays in transit as an open discrepancy for an approver.'))
                ->form([Textarea::make('note')->label(__('Why the rest did not arrive'))->required()->minLength(5)->maxLength(1000)])
                ->action(fn (StockMovement $m, array $data) => $this->runDomain(fn () => $svc()->closeReceiving($m, $data['note']), __('Receiving closed'))),
            Action::make('resolve')->label(__('Resolve discrepancy'))->icon('heroicon-o-scale')->color('danger')
                ->visible(fn (StockMovement $m) => $m->hasOpenDiscrepancy() && $can('requisition.approve'))
                ->form(fn (StockMovement $m) => [
                    Select::make('item_id')->label(__('Item'))->required()
                        ->options($m->items->where('discrepancy_status', StockMovementItem::DISCREPANCY_OPEN)
                            ->mapWithKeys(fn (StockMovementItem $i) => [$i->id => $i->product->name.': '.bcadd((string) $i->damaged_kg, (string) $i->shortage_kg, 3).' kg '.__('damaged / short')])),
                    Select::make('action')->label(__('Decision'))->required()->options([
                        'write_off' => __('Write off (lost — taken out of stock)'),
                        'return' => __('Returned to the source godown'),
                        'accept' => __('Accept into the destination godown'),
                    ]),
                    Textarea::make('note')->label(__('Reason'))->required()->minLength(5)->maxLength(1000),
                ])
                ->action(fn (array $data) => $this->runDomain(fn () => $svc()->resolve(StockMovementItem::query()->findOrFail($data['item_id']), $data['action'], $data['note']), __('Discrepancy resolved'))),
            Action::make('cancel')->label(__('Cancel'))->icon('heroicon-o-no-symbol')->color('gray')
                ->visible(fn (StockMovement $m) => $is($m, StockMovement::DRAFT, StockMovement::PENDING, StockMovement::APPROVED) && ($can('requisition.create') || $can('requisition.approve')))
                ->form([Textarea::make('note')->label(__('Reason'))->required()->minLength(5)->maxLength(1000)])
                ->action(fn (StockMovement $m, array $data) => $this->runDomain(fn () => $svc()->cancel($m, $data['note']), __('Cancelled'))),
        ];
    }
}
