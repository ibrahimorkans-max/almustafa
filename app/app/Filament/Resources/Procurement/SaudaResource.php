<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement;

use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Procurement\SaudaResource\Pages;
use App\Filament\Support\HidesArchived;
use App\Filament\Support\PrintButton;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\Units;
use App\Filament\Support\VarietySelect;
use App\Models\LoginAccount;
use App\Models\Masters\Product;
use App\Models\Procurement\Sauda;
use App\Models\Procurement\SaudaEvent;
use App\Support\Locales;
use App\Support\TenantFeatureFlags;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Set;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section as InfoSection;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SaudaResource extends Resource
{
    use HidesArchived;
    use TranslatesResourceLabels;

    protected static ?string $model = Sauda::class;

    protected static ?string $recordTitleAttribute = 'number';

    /** Found by the search box in the top bar (partial match, this mill only, and only for people who may open the list). */
    public static function getGloballySearchableAttributes(): array
    {
        return ['number'];
    }

    protected static ?string $navigationIcon = 'heroicon-o-document-check';

    protected static ?string $navigationGroup = 'Procurement';

    protected static ?string $navigationLabel = 'Saudas (deals)';

    protected static ?string $modelLabel = 'sauda';

    protected static ?int $navigationSort = 30;

    /** Purchase deals here; sales deals in SalesSaudaResource (same model and lifecycle). */
    public const DIRECTION = 'purchase';

    /** @return Builder<Sauda> */
    public static function getEloquentQuery(): Builder
    {
        /** @var LoginAccount $me */
        $me = Filament::auth()->user();
        /** @var Builder<Sauda> $query */
        $query = parent::getEloquentQuery()->with(['party', 'broker', 'product', 'paddyVariety'])->where('direction', static::DIRECTION);

        return $query->tap(fn (Builder $q) => (new Sauda)->scopeVisibleTo($q, $me, static::DIRECTION));
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            Sauda::STATUS_PENDING => 'warning',
            Sauda::STATUS_CONFIRMED, Sauda::STATUS_IN_DELIVERY => 'info',
            Sauda::STATUS_COMPLETED => 'success',
            Sauda::STATUS_CANCELLED, Sauda::STATUS_EXPIRED => 'danger',
            default => 'gray',
        };
    }

    /**
     * Form for creating deals. Quantities in maund (40 kg), rates in Rs per maund.
     * (Filament injects relationship-query closure arguments by NAME: they must be called $query.)
     */
    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make(__('Parties & product'))->columns(3)->schema([
                Select::make('party_id')->label(__('Seller'))->required()->searchable()->preload()
                    ->relationship('party', 'name', fn (Builder $query) => $query->whereRaw('(is_vendor OR is_farmer)')),
                Select::make('broker_party_id')->label(__('Broker / agent'))->searchable()->preload()
                    ->relationship('broker', 'name', fn (Builder $query) => $query->where('is_broker', true)),
                VarietySelect::make()->live()
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        // The paddy product of this variety, when there is exactly one.
                        $ids = $state === null ? [] : Product::query()->where('category', 'paddy')->where('status', 'active')
                            ->where('paddy_variety_id', $state)->limit(2)->pluck('id')->all();
                        if (count($ids) === 1) {
                            $set('product_id', $ids[0]);
                        }
                    }),
                ProductSelect::make('product_id', ['paddy'])->required(),
            ]),
            Section::make(__('Terms'))->columns(3)->schema([
                TextInput::make('quantity_maund')->label(__('Quantity (maund)'))->required()->regex(Units::DECIMAL_3),
                TextInput::make('rate_rupees')->label(__('Rate (Rs per maund)'))->required()->regex(Units::DECIMAL_2),
                TextInput::make('tolerance_percent')->label(__('Delivery tolerance (± %)'))->default('5')->regex(Units::DECIMAL_2),
                TextInput::make('brokerage_rupees')->label(__('Brokerage (Rs per maund)'))->default('0')->regex(Units::DECIMAL_2),
                TextInput::make('moisture_max_percent')->hidden(fn () => TenantFeatureFlags::hidesLabTests())->label(__('Max moisture (%)'))->default('17')->regex(Units::DECIMAL_2),
                TextInput::make('payment_days')->integer()->minValue(0)->maxValue(365)->default(0),
                DatePicker::make('delivery_from')->required(),
                DatePicker::make('delivery_to')->required()->afterOrEqual('delivery_from'),
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toTerms(array $data): array
    {
        return [
            'party_id' => $data['party_id'],
            'broker_party_id' => $data['broker_party_id'] ?? null,
            'product_id' => $data['product_id'],
            'paddy_variety_id' => $data['paddy_variety_id'] ?? null,
            'quantity_kg' => Units::maundToKg((string) $data['quantity_maund']),
            'rate_paise_per_maund' => Units::rupeesToPaise((string) $data['rate_rupees']),
            'tolerance_bp' => Units::percentToBp((string) ($data['tolerance_percent'] ?? '5')) ?? 500,
            'brokerage_paise_per_maund' => Units::rupeesToPaise((string) ($data['brokerage_rupees'] ?? '0')),
            'quality_terms' => TenantFeatureFlags::hidesLabTests() ? null : ['moisture_max_bp' => Units::percentToBp((string) ($data['moisture_max_percent'] ?? '17'))],
            'payment_days' => (int) ($data['payment_days'] ?? 0),
            'delivery_from' => $data['delivery_from'],
            'delivery_to' => $data['delivery_to'],
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->searchable()->sortable(),
                TextColumn::make('party.name')->label(__('Seller'))->searchable(),
                TextColumn::make('broker.name')->label(__('Broker'))->placeholder('—'),
                TextColumn::make('product.name')->label(__('Product'))
                    ->description(fn (Sauda $r) => $r->paddyVariety?->name),
                TextColumn::make('quantity_kg')->label(__('Qty (maund)'))->formatStateUsing(fn (string $state) => Units::kgToMaund($state))->alignEnd(),
                TextColumn::make('rate_paise_per_maund')->label(__('Rate / maund'))->formatStateUsing(fn (int $state) => Units::paiseToRupees($state))->alignEnd(),
                TextColumn::make('delivered_kg')->label(__('Delivered (maund)'))->formatStateUsing(fn (string $state) => Units::kgToMaund($state))->alignEnd(),
                TextColumn::make('status')->badge()->color(fn (string $state) => static::statusColor($state)),
                TextColumn::make('delivery_to')->label(__('Deliver by'))->date()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(Locales::options(array_combine(
                    ['draft', 'pending_approval', 'confirmed', 'in_delivery', 'completed', 'cancelled', 'expired'],
                    ['Draft', 'Pending approval', 'Confirmed', 'In delivery', 'Completed', 'Cancelled', 'Expired'],
                ))),
                SelectFilter::make('party_id')->label(__('Party'))->relationship('party', 'name')->searchable(),
                SelectFilter::make('product_id')->label(__('Product'))->relationship('product', 'name')->searchable(),
                Filter::make('dates')->form([DatePicker::make('from')->label(__('Made from')), DatePicker::make('until')->label(__('Made until'))])
                    ->query(fn (Builder $q, array $data) => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->actions([ViewAction::make(), PrintButton::row('sauda')]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            InfoSection::make()->columns(4)->schema([
                TextEntry::make('number'),
                TextEntry::make('status')->badge()->color(fn (string $state) => static::statusColor($state)),
                TextEntry::make('party.name')->label(__('Seller')),
                TextEntry::make('broker.name')->label(__('Broker'))->placeholder('—'),
                TextEntry::make('product.name')->label(__('Product')),
                TextEntry::make('paddyVariety.name')->label(__('Paddy variety'))->placeholder('—')->visible(fn (Sauda $r) => $r->paddy_variety_id !== null),
                TextEntry::make('quantity_kg')->label(__('Quantity'))->formatStateUsing(fn (string $state) => Units::kgToMaund($state).' maund'),
                TextEntry::make('rate_paise_per_maund')->label(__('Rate'))->formatStateUsing(fn (int $state) => Units::paiseToRupees($state).' / maund'),
                TextEntry::make('tolerance_bp')->label(__('Tolerance'))->formatStateUsing(fn (int $state) => '± '.Units::bpToPercent($state)),
                TextEntry::make('brokerage_paise_per_maund')->label(__('Brokerage'))->formatStateUsing(fn (int $state) => Units::paiseToRupees($state).' / maund'),
                TextEntry::make('delivered_kg')->label(__('Delivered'))->formatStateUsing(fn (string $state) => Units::kgToMaund($state).' maund'),
                TextEntry::make('delivery_from')->date(),
                TextEntry::make('delivery_to')->date(),
                TextEntry::make('payment_days'),
                TextEntry::make('quality_terms.moisture_max_bp')->hidden(fn () => TenantFeatureFlags::hidesLabTests())->label(__('Max moisture'))->formatStateUsing(fn ($state) => Units::bpToPercent($state === null ? null : (int) $state)),
                TextEntry::make('close_reason')->placeholder('—')->columnSpan(2),
            ]),
            InfoSection::make('History')->schema([
                RepeatableEntry::make('events')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('occurred_at')->label(__('When'))->dateTime(),
                    TextEntry::make('event')->badge(),
                    TextEntry::make('actor.username')->label(__('Who'))->placeholder('system'),
                    TextEntry::make('details')->label(__('Details'))->state(fn (SaudaEvent $record) => collect($record->data ?? [])
                        ->except(['terms'])->map(fn ($v, $k) => $k.': '.(is_scalar($v) ? (is_bool($v) ? ($v ? 'yes' : 'no') : $v) : json_encode($v)))->implode(', ') ?: '—'),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSaudas::route('/'),
            'create' => Pages\CreateSauda::route('/create'),
            'view' => Pages\ViewSauda::route('/{record}'),
        ];
    }
}
