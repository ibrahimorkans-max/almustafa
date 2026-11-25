<?php

declare(strict_types=1);

namespace App\Filament\Resources\MillNetworkResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\MillNetworkResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMillNetworks extends ManageRecords
{
    use TranslatesLabels;

    protected static string $resource = MillNetworkResource::class;

    protected ?string $subheading = 'Sign-ins from these lines are trusted for everyone. Elsewhere a person\'s own approved device is trusted whatever its IP; a new device or a new country is still checked.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('Add mill network'))];
    }
}
