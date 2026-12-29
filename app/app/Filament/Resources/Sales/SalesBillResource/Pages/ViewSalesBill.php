<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sales\SalesBillResource\Pages;

use App\Domain\Sales\SalesBillService;
use App\Domain\Sales\SalesDocuments;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Sales\SalesBillResource;
use App\Filament\Support\PrintButton;
use App\Filament\Support\PrintedReceiptField;
use App\Filament\Support\RequestsVoucherReversal;
use App\Filament\Support\RunsDomainActions;
use App\Filament\Support\Units;
use App\Filament\Support\WhatsAppFileButton;
use App\Models\Sales\SalesBill;
use App\Support\Values\Money;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;

class ViewSalesBill extends ViewRecord
{
    use RunsDomainActions;
    use TranslatesLabels;

    protected static string $resource = SalesBillResource::class;

    protected function getHeaderActions(): array
    {
        $can = fn (string $p) => Filament::auth()->user()?->can($p) ?? false;

        return [
            Action::make('discount')->label(__('Discount'))->icon('heroicon-o-receipt-percent')->color('gray')
                ->visible(fn (SalesBill $b) => $b->status === SalesBill::DRAFT && $can('ledger.post'))
                ->modalDescription(__('Rupees taken off this bill. Empty or 0 = no discount.'))
                ->fillForm(fn (SalesBill $b) => ['discount' => $b->discount_paise > 0 ? Money::paise($b->discount_paise)->toDecimal() : null])
                ->form([TextInput::make('discount')->label(__('Discount (Rs)'))->regex(Units::DECIMAL_2)->prefix('Rs')])
                ->action(fn (SalesBill $b, array $data) => $this->runDomain(fn () => app(SalesBillService::class)->setDiscount($b,
                    Money::rupees((string) ($data['discount'] ?: '0'))->paise), 'Discount saved')),
            PrintedReceiptField::header(),
            Action::make('post')->label(__('Post invoice'))->icon('heroicon-o-check')->color('success')
                ->visible(fn (SalesBill $b) => $b->status === SalesBill::DRAFT && $can('ledger.post'))
                ->requiresConfirmation()
                ->modalDescription(__('Assigns the invoice number and posts the sales voucher (buyer, sales, output sales tax). It cannot be edited afterwards.'))
                ->form([Textarea::make('note')->maxLength(1000)])
                ->action(fn (SalesBill $b, array $data) => $this->runDomain(fn () => app(SalesBillService::class)->post($b, $data['note'] ?? null), 'Invoice posted')),
            PrintButton::dialog('printInvoice', 'Print invoice', fn (SalesBill $b) => [app(SalesDocuments::class)->invoicePdf($b), str_replace('/', '-', (string) $b->number).'.pdf'])
                ->visible(fn (SalesBill $b) => $b->status === SalesBill::POSTED),
            Action::make('pdf')->label(__('Download invoice (PDF)'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->visible(fn (SalesBill $b) => $b->status === SalesBill::POSTED)
                ->action(fn (SalesBill $b) => response()->streamDownload(
                    fn () => print app(SalesDocuments::class)->invoicePdf($b),
                    str_replace('/', '-', (string) $b->number).'.pdf',
                    ['Content-Type' => 'application/pdf'],
                )),
            WhatsAppFileButton::header('whatsappInvoice', fn (SalesBill $b) => ['party' => $b->party, 'document' => $b->isSalesTaxInvoice() ? 'sales tax invoice' : 'invoice',
                'number' => (string) $b->number, 'file' => str_replace('/', '-', (string) $b->number).'.pdf', 'pdf' => fn () => app(SalesDocuments::class)->invoicePdf($b)],
                fn (SalesBill $b) => $b->status === SalesBill::POSTED),
            Action::make('cancelDraft')->label(__('Cancel draft'))->color('gray')
                ->visible(fn (SalesBill $b) => $b->status === SalesBill::DRAFT && $can('ledger.post'))
                ->form([Textarea::make('reason')->required()->minLength(5)->maxLength(1000)])
                ->action(fn (SalesBill $b, array $data) => $this->runDomain(fn () => app(SalesBillService::class)->cancelDraft($b, $data['reason']), 'Draft cancelled')),
            RequestsVoucherReversal::action(fn () => $this->record->getAttribute('status') === SalesBill::POSTED ? $this->record->getAttribute('voucher_id') : null),
        ];
    }
}
