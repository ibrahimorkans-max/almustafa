<?php

declare(strict_types=1);

namespace App\Filament\Resources\Production\ProductionBatchResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Production\ProductionBatchResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProductionBatches extends ListRecords
{
    use TranslatesLabels;

    protected static string $resource = ProductionBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('plan')->label(__('Plan a batch (approval and posting)'))->icon('heroicon-o-clipboard-document-check')
                ->url(ProductionBatchResource::getUrl('plan'))->visible(fn () => PlanProductionBatch::canAccess()),
            CreateAction::make()->label(__('Create batch'))->icon('heroicon-o-plus')->color('gray')
                ->tooltip(__('The quick way: paddy and outputs move in stock as each is logged.')),
        ];
    }
}
