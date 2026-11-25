<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory\StockMovementResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\StockMovementResource;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use Filament\Actions\CreateAction;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

/** The stock movement dashboard: a tab per stage with its count. */
class ListStockMovements extends ListRecords
{
    use TranslatesLabels;

    protected static string $resource = StockMovementResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('New stock transfer'))];
    }

    public function getTabs(): array
    {
        $count = fn (array $statuses) => StockMovement::query()->whereIn('status', $statuses)->count();
        $tab = fn (string $label, array $statuses) => Tab::make(__($label))->badge($count($statuses) ?: null)
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', $statuses));

        return [
            'all' => Tab::make(__('All movements'))->badge(StockMovement::query()->count() ?: null),
            'pending' => $tab('Pending approval', [StockMovement::PENDING])->badgeColor('warning'),
            'approved' => $tab('Approved, to dispatch', [StockMovement::APPROVED]),
            'transit' => $tab('In transit', [StockMovement::DISPATCHED]),
            'partial' => $tab('Partially received', [StockMovement::PARTIAL]),
            'discrepancy' => Tab::make(__('Discrepancies'))->badgeColor('danger')
                ->badge(StockMovement::query()->whereHas('items', fn ($q) => $q->where('discrepancy_status', StockMovementItem::DISCREPANCY_OPEN))->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('items', fn ($q) => $q->where('discrepancy_status', StockMovementItem::DISCREPANCY_OPEN))),
            'received' => $tab('Completed', [StockMovement::RECEIVED]),
            'draft' => $tab('Drafts', [StockMovement::DRAFT]),
            'closed' => $tab('Rejected / cancelled', [StockMovement::REJECTED, StockMovement::CANCELLED]),
        ];
    }
}
