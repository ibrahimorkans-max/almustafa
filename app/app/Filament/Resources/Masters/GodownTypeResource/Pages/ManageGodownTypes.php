<?php

declare(strict_types=1);

namespace App\Filament\Resources\Masters\GodownTypeResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Masters\GodownTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageGodownTypes extends ManageRecords
{
    use TranslatesLabels;

    protected static string $resource = GodownTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('New godown type'))];
    }
}
