<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory\StockMovementResource\Pages;

use App\Domain\Inventory\StockMovements;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\StockMovementResource;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

/** A draft movement may still be changed. */
class EditStockMovement extends EditRecord
{
    use TranslatesLabels;

    protected static string $resource = StockMovementResource::class;

    protected function authorizeAccess(): void
    {
        $me = Filament::auth()->user();
        /** @var StockMovement $record */
        $record = $this->getRecord();
        abort_unless($me instanceof LoginAccount && $me->hasPermission('requisition.create') && $record->isEditable(), 403);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var StockMovement $record */
        $record = $this->getRecord();
        $data['items'] = $record->items->map(fn (StockMovementItem $i) => [
            'product_id' => $i->product_id, 'lot_id' => $i->lot_id, 'quantity_kg' => (string) $i->quantity_kg, 'note' => $i->note,
        ])->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            /** @var StockMovement $record */
            return app(StockMovements::class)->update(
                $record,
                Godown::query()->findOrFail($data['from_godown_id']),
                Godown::query()->findOrFail($data['to_godown_id']),
                array_values(array_map(fn (array $r) => [
                    'product_id' => (string) ($r['product_id'] ?? ''), 'quantity_kg' => (string) ($r['quantity_kg'] ?? ''),
                    'lot_id' => $r['lot_id'] ?? null, 'note' => $r['note'] ?? null,
                ], (array) ($data['items'] ?? []))),
                CarbonImmutable::parse((string) $data['movement_date']),
                $data['reason'] ?? null,
                $data['remarks'] ?? null,
            );
        } catch (BusinessRuleViolation $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return StockMovementResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
