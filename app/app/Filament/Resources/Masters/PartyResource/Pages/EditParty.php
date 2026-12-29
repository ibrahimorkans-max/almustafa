<?php

declare(strict_types=1);

namespace App\Filament\Resources\Masters\PartyResource\Pages;

use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Pages\PartyActivitiesPage;
use App\Filament\Pages\PartyTransactionsPage;
use App\Filament\Resources\Masters\PartyResource;
use App\Filament\Support\PartyLogin;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditParty extends EditRecord
{
    use TranslatesLabels;

    protected static string $resource = PartyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PartyLogin::action(),
            // Every entry on the party's account, like a bank statement.
            Action::make('transactions')->label(__('Transactions'))->icon('heroicon-o-queue-list')->color('gray')
                ->visible(fn () => PartyTransactionsPage::canAccess())
                ->url(fn () => PartyTransactionsPage::getUrl().'?party='.$this->record->getKey()),
            // Everything done with the party, like an audit log of it.
            Action::make('activities')->label(__('Activities'))->icon('heroicon-o-clock')->color('gray')
                ->visible(fn () => PartyActivitiesPage::canAccess())
                ->url(fn () => PartyActivitiesPage::getUrl().'?party='.$this->record->getKey()),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PartyResource::mutate($data, $this->form->getRawState());
    }
}
