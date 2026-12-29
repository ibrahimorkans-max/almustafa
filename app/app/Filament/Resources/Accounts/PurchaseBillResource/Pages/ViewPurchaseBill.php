<?php

declare(strict_types=1);

namespace App\Filament\Resources\Accounts\PurchaseBillResource\Pages;

use App\Domain\Accounts\AccountsDocuments;
use App\Domain\Accounts\PurchaseBillService;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Accounts\PurchaseBillResource;
use App\Filament\Support\AttachmentsPanel;
use App\Filament\Support\PrintButton;
use App\Filament\Support\PrintedReceiptField;
use App\Filament\Support\RequestsVoucherReversal;
use App\Filament\Support\RunsDomainActions;
use App\Filament\Support\Units;
use App\Filament\Support\WhatsAppFileButton;
use App\Models\Accounts\PurchaseBill;
use App\Support\Values\Money;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;

class ViewPurchaseBill extends ViewRecord
{
    use RunsDomainActions;
    use TranslatesLabels;

    protected static string $resource = PurchaseBillResource::class;

    protected function getHeaderActions(): array
    {
        $can = fn (string $p) => Filament::auth()->user()?->can($p) ?? false;

        return [
            AttachmentsPanel::action(),
            Action::make('discount')->label(__('Discount'))->icon('heroicon-o-receipt-percent')->color('gray')
                ->visible(fn (PurchaseBill $b) => $b->status === PurchaseBill::DRAFT && $can('ledger.post'))
                ->modalDescription(__('Rupees taken off this bill. Empty or 0 = no discount.'))
                ->fillForm(fn (PurchaseBill $b) => ['discount' => $b->discount_paise > 0 ? Money::paise($b->discount_paise)->toDecimal() : null])
                ->form([TextInput::make('discount')->label(__('Discount (Rs)'))->regex(Units::DECIMAL_2)->prefix('Rs')])
                ->action(fn (PurchaseBill $b, array $data) => $this->runDomain(fn () => app(PurchaseBillService::class)->setDiscount($b,
                    Money::rupees((string) ($data['discount'] ?: '0'))->paise), 'Discount saved')),
            PrintedReceiptField::header(),
            Action::make('post')->label(__('Post to books'))->icon('heroicon-o-check')->color('success')
                ->visible(fn (PurchaseBill $b) => $b->status === PurchaseBill::DRAFT && $can('ledger.post'))
                ->requiresConfirmation()
                ->modalDescription(__('Posts the purchase voucher (party, rate cut, round-off, brokerage). It cannot be edited afterwards, only reversed.'))
                ->form([Textarea::make('note')->maxLength(1000)])
                ->action(fn (PurchaseBill $b, array $data) => $this->runDomain(fn () => app(PurchaseBillService::class)->post($b, $data['note'] ?? null), 'Bill posted')),
            PrintButton::dialog('printBill', 'Print purchase bill', fn (PurchaseBill $b) => [app(AccountsDocuments::class)->purchaseBillPdf($b), str_replace('/', '-', (string) $b->number).'.pdf'])
                ->visible(fn (PurchaseBill $b) => $b->status === PurchaseBill::POSTED),
            Action::make('pdf')->label(__('Download bill (PDF)'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->visible(fn (PurchaseBill $b) => $b->status === PurchaseBill::POSTED)
                ->action(fn (PurchaseBill $b) => response()->streamDownload(
                    fn () => print app(AccountsDocuments::class)->purchaseBillPdf($b),
                    str_replace('/', '-', (string) $b->number).'.pdf',
                    ['Content-Type' => 'application/pdf'],
                )),
            WhatsAppFileButton::header('whatsappBill', fn (PurchaseBill $b) => ['party' => $b->party, 'document' => 'purchase bill',
                'number' => (string) $b->number, 'file' => str_replace('/', '-', (string) $b->number).'.pdf', 'pdf' => fn () => app(AccountsDocuments::class)->purchaseBillPdf($b)],
                fn (PurchaseBill $b) => $b->status === PurchaseBill::POSTED),
            Action::make('cancelDraft')->label(__('Cancel draft'))->color('gray')
                ->visible(fn (PurchaseBill $b) => $b->status === PurchaseBill::DRAFT && $can('ledger.post'))
                ->form([Textarea::make('reason')->required()->minLength(5)->maxLength(1000)])
                ->action(fn (PurchaseBill $b, array $data) => $this->runDomain(fn () => app(PurchaseBillService::class)->cancelDraft($b, $data['reason']), 'Draft cancelled')),
            RequestsVoucherReversal::action(fn () => $this->record->getAttribute('status') === PurchaseBill::POSTED ? $this->record->getAttribute('voucher_id') : null),
        ];
    }
}
