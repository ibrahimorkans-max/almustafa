<?php

declare(strict_types=1);

namespace App\Filament\Resources\Accounts;

use App\Domain\Accounts\PurchaseBillService;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Accounts\PaymentResource\Pages;
use App\Filament\Support\AttachmentsPanel;
use App\Filament\Support\PeriodFilter;
use App\Filament\Support\PrintedReceiptField;
use App\Filament\Support\Units;
use App\Models\Accounts\LedgerAccount;
use App\Models\Accounts\Payment;
use App\Models\Accounts\PurchaseBill;
use App\Models\Masters\Party;
use App\Models\Masters\PartyBankAccount;
use App\Support\Locales;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Payment requests. The payee is always the party's approved bank account — there is no field
 * to type a beneficiary account here.
 */
class PaymentResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = Payment::class;

    protected static ?string $recordTitleAttribute = 'number';

    /** Found by the search box in the top bar (partial match, this mill only, and only for people who may open the list). */
    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'reference'];
    }

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Accounts';

    protected static ?string $navigationLabel = 'Payments';

    protected static ?string $slug = 'payments';

    protected static ?int $navigationSort = 20;

    /** @var array<string, string> */
    public const STATUS_LABELS = [
        'pending' => 'Waiting for approval', 'first_approved' => 'Waiting for 2nd approval', 'approved' => 'Released',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'reversed' => 'Reversed',
    ];

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'approved' => 'success', 'rejected', 'cancelled', 'reversed' => 'danger', default => 'warning',
        };
    }

    /** @return array<string, string> outstanding posted bills of a party, oldest due first */
    public static function billOptions(?string $partyId): array
    {
        if ($partyId === null) {
            return [];
        }
        $service = app(PurchaseBillService::class);

        return PurchaseBill::query()->where('party_id', $partyId)->where('status', PurchaseBill::POSTED)->orderBy('due_date')->get()
            ->filter(fn (PurchaseBill $b) => $service->outstanding($b) > 0)
            ->mapWithKeys(fn (PurchaseBill $b) => [$b->id => sprintf('%s · due %s · %s outstanding',
                $b->number, $b->due_date->format('d M'), Units::paiseToRupees($service->outstanding($b)))])
            ->all();
    }

    /** Whether the party has an approved (active) bank account to pay into. */
    public static function hasApprovedAccount(?string $partyId): bool
    {
        return $partyId !== null && PartyBankAccount::query()->where('party_id', $partyId)->where('status', 'active')->exists();
    }

    public static function form(Form $form): Form
    {
        return $form->columns(2)->schema([
            Select::make('party_id')->label(__('Pay to'))->required()->searchable()->live()
                ->options(fn () => Party::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')),
            Select::make('mode')->options(Locales::options(Payment::MODES))->default('ibft')->required()->live(),
            Select::make('from_ledger_id')->label(__('From'))->required()
                ->options(fn (Get $get) => LedgerAccount::query()->where('status', 'active')
                    ->where('kind', $get('mode') === 'cash' ? 'cash' : 'bank')->orderBy('name')->get()
                    ->mapWithKeys(fn (LedgerAccount $l) => [$l->id => $l->displayName()])),
            DatePicker::make('payment_date')->label(__('Date'))->default(now())->required(),
            TextInput::make('amount')->label(__('Amount (Rs)'))->required()->regex(Units::DECIMAL_2),
            PrintedReceiptField::input(),
            CheckboxList::make('bills')->label(__('Against bills (settled oldest first; any remainder is on account)'))
                ->options(fn (Get $get) => self::billOptions($get('party_id')))->columnSpanFull(),
            Placeholder::make('payee')->label(__('Paid into'))->columnSpanFull()
                ->visible(fn (Get $get) => in_array($get('mode'), Payment::BANK_MODES, true) && self::hasApprovedAccount($get('party_id')))
                ->content(__('The party\'s approved bank account, unless you type another one below. The details are frozen with this request.')),
            // Any account: typed in with the request (shown on its approval before the money is released).
            TextInput::make('account_holder')->label(__('Account holder'))->maxLength(120)
                ->visible(fn (Get $get) => in_array($get('mode'), Payment::BANK_MODES, true))
                ->required(fn (Get $get) => in_array($get('mode'), Payment::BANK_MODES, true) && ! self::hasApprovedAccount($get('party_id')))
                ->helperText(fn (Get $get) => self::hasApprovedAccount($get('party_id')) ? 'Leave empty to pay into the party\'s approved account.' : 'The party has no approved account: type the account to pay into.'),
            TextInput::make('account_number')->label(__('Account number or IBAN'))->maxLength(40)
                ->visible(fn (Get $get) => in_array($get('mode'), Payment::BANK_MODES, true))
                ->required(fn (Get $get) => in_array($get('mode'), Payment::BANK_MODES, true) && ! self::hasApprovedAccount($get('party_id'))),
            TextInput::make('bank_name')->label(__('Bank'))->maxLength(80)
                ->visible(fn (Get $get) => in_array($get('mode'), Payment::BANK_MODES, true)),
            Textarea::make('narration')->maxLength(500)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['party', 'fromLedger', 'printedReceipt']))
            ->columns([
                TextColumn::make('number')->searchable(),
                PrintedReceiptField::column(),
                TextColumn::make('payment_date')->label(__('Date'))->date('d M Y')->sortable(),
                TextColumn::make('party.name')->label(__('Party'))->searchable(),
                TextColumn::make('mode')->formatStateUsing(fn (string $state) => Payment::MODES[$state] ?? $state),
                TextColumn::make('amount_paise')->label(__('Amount'))->alignEnd()->formatStateUsing(fn (int $state) => Units::paiseToRupees($state)),
                TextColumn::make('payee')->label(__('Into'))->state(fn (Payment $r) => $r->payee ? "{$r->payee['bank_code']} …{$r->payee['last4']}" : '—'),
                TextColumn::make('status')->badge()->color(fn (string $state) => self::statusColor($state))
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state),
                TextColumn::make('reference')->label(__('Transaction / cheque'))->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([PeriodFilter::make('payment_date'), SelectFilter::make('status')->options(Locales::options(self::STATUS_LABELS))])
            ->actions([ViewAction::make()]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make()->columns(4)->schema([
                TextEntry::make('number'),
                PrintedReceiptField::entry(),
                TextEntry::make('status')->badge()->color(fn (string $state) => self::statusColor($state))
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state),
                TextEntry::make('party.name')->label(__('Party')),
                TextEntry::make('amount_paise')->label(__('Amount'))->formatStateUsing(fn (int $state) => Units::paiseToRupees($state))->weight('bold'),
                TextEntry::make('mode')->formatStateUsing(fn (string $state) => Payment::MODES[$state] ?? $state),
                TextEntry::make('fromLedger.name')->label(__('From')),
                TextEntry::make('payment_date')->date('d M Y'),
                TextEntry::make('reference')->label(__('Transaction ID / cheque'))->placeholder('—'),
                TextEntry::make('payee_view')->label(__('Paid into (frozen)'))->columnSpanFull()
                    ->state(fn (Payment $r) => $r->payee ? "{$r->payee['holder']} · {$r->payee['bank_name']} · {$r->payee['bank_code']} · a/c …{$r->payee['last4']}" : 'Cash'),
                TextEntry::make('narration')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('Against bills'))->schema([
                RepeatableEntry::make('allocations')->hiddenLabel()->columns(2)->schema([
                    TextEntry::make('bill.number')->label(__('Bill')),
                    TextEntry::make('amount_paise')->label(__('Amount'))->formatStateUsing(fn (int $state) => Units::paiseToRupees($state)),
                ]),
            ]),
            AttachmentsPanel::section(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayments::route('/'),
            'create' => Pages\CreatePayment::route('/request'),
            'view' => Pages\ViewPayment::route('/{record}'),
        ];
    }
}
