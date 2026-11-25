<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory\StockMovementResource\Pages;

use App\Domain\Inventory\StockMovements;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\StockMovementResource;
use App\Models\Masters\Godown;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateStockMovement extends CreateRecord
{
    use TranslatesLabels;

    protected static string $resource = StockMovementResource::class;

    protected static bool $canCreateAnother = false;

    /** Saved as a draft, or sent straight for approval. */
    public bool $submitNow = true;

    protected function getFormActions(): array
    {
        return [
            Action::make('submit')->label(__('Save and send for approval'))->action(function (): void {
                $this->submitNow = true;
                $this->create();
            })->keyBindings(['mod+s']),
            Action::make('draft')->label(__('Save as draft'))->color('gray')->action(function (): void {
                $this->submitNow = false;
                $this->create();
            }),
            $this->getCancelFormAction(),
        ];
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(StockMovements::class)->create(
                Godown::query()->findOrFail($data['from_godown_id']),
                Godown::query()->findOrFail($data['to_godown_id']),
                array_values(array_map(fn (array $r) => [
                    'product_id' => (string) ($r['product_id'] ?? ''), 'quantity_kg' => (string) ($r['quantity_kg'] ?? ''),
                    'lot_id' => $r['lot_id'] ?? null, 'note' => $r['note'] ?? null,
                ], (array) ($data['items'] ?? []))),
                CarbonImmutable::parse((string) $data['movement_date']),
                $data['reason'] ?? null,
                $data['remarks'] ?? null,
                $this->submitNow,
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

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->submitNow ? __('Stock transfer sent for approval') : __('Stock transfer saved as a draft');
    }
}
