<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory\PaddyLotResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\PaddyLotResource;
use Filament\Resources\Pages\ListRecords;

class ListPaddyLots extends ListRecords
{
    use TranslatesLabels;

    protected static string $resource = PaddyLotResource::class;

    protected ?string $subheading = 'A lot is made for every receipt of paddy. Trace shows where it is now and which batches milled it.';
}
