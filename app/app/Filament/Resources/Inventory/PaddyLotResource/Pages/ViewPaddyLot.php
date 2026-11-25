<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory\PaddyLotResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\PaddyLotResource;
use Filament\Resources\Pages\ViewRecord;

class ViewPaddyLot extends ViewRecord
{
    use TranslatesLabels;

    protected static string $resource = PaddyLotResource::class;
}
