<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory;

use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockMovements;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Inventory\StockMovementResource\Pages;
use App\Filament\Support\PrintButton;
use App\Filament\Support\Units;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Support\Locales;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stock moved between godowns: approval, dispatch into transit, partial or full receipt, and
 * shortages or damage held in transit until an approver resolves them.
 */
class StockMovementResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = StockMovement::class;

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Stock & production';

    protected static ?string $navigationLabel = 'Stock transfers';

    protected static ?string $modelLabel = 'stock transfer';

    protected static ?string $slug = 'stock-transfers';

    protected static ?int $navigationSort = 15;

    public static function getGloballySearchableAttributes(): array
    {
        return ['number'];
    }

    public static function getNavigationBadge(): ?string
    {
        $me = auth()->user();
        if (! $me instanceof LoginAccount || ! $me->hasPermission('requisition.approve')) {
            return null;
        }
        $n = StockMovement::query()->where('status', StockMovement::PENDING)->count();

        return $n > 0 ? (string) $n : null;
    }

    /** Godowns a person may move stock between (the "In transit" godown is the system's). */
    public static function godowns(): array
    {
        return RequisitionResource::godownOptions();
    }

    public static function form(Form $form): Form
    {
        $stock = fn () => app(StockMovements::class);

        return $form->columns(3)->schema([
            Placeholder::make('number')->label(__('Movement number'))->content(fn (?StockMovement $record) => $record->number ?? __('Given when saved')),
            DatePicker::make('movement_date')->label(__('Movement date'))->default(now())->required()->maxDate(now()->addDay()),
            TextInput::make('reason')->label(__('Transfer reason'))->maxLength(160)->placeholder(__('For milling, space, sale from the other godown …')),
            Select::make('from_godown_id')->label(__('From godown'))->options(fn () => self::godowns())->required()->live()->searchable(),
            Select::make('to_godown_id')->label(__('To godown'))->options(fn () => self::godowns())->required()->searchable()->different('from_godown_id'),
            Textarea::make('remarks')->rows(1)->maxLength(2000),
            Repeater::make('items')->label(__('Products'))->columnSpanFull()->columns(4)->minItems(1)->defaultItems(1)
                ->addActionLabel(__('Add product'))->reorderable(false)
                ->schema([
                    Select::make('product_id')->label(__('Product'))->required()->searchable()->live()
                        ->options(fn () => Product::query()->where('status', 'active')->where('is_stock_item', true)->orderBy('name')->pluck('name', 'id')),
                    Select::make('lot_id')->label(__('Paddy lot (optional)'))->searchable()
                        ->visible(fn (Get $get) => Product::query()->whereKey($get('product_id'))->value('category') === 'paddy')
                        ->options(fn (Get $get) => self::lotOptions($get('product_id'), $get('../../from_godown_id')))
                        ->helperText(__('Empty: the oldest lots go first.')),
                    TextInput::make('quantity_kg')->label(__('Transfer quantity (kg)'))->required()->regex(Units::DECIMAL_3)
                        ->helperText(fn (Get $get) => self::availableText($get('product_id'), $get('../../from_godown_id'))),
                    TextInput::make('note')->label(__('Note'))->maxLength(500),
                ]),
        ]);
    }

    public static function availableText(?string $productId, ?string $godownId): ?string
    {
        $product = $productId ? Product::query()->find($productId) : null;
        $godown = $godownId ? Godown::query()->find($godownId) : null;
        if ($product === null || $godown === null) {
            return null;
        }

        return __('Available').': '.number_format((float) app(StockMovements::class)->availableKg($product, $godown), 3).' kg ('
            .Units::kgToMaund(app(StockMovements::class)->availableKg($product, $godown)).' '.__('maund').')';
    }

    /** @return array<string, string> */
    public static function lotOptions(?string $productId, ?string $godownId): array
    {
        $product = $productId ? Product::query()->find($productId) : null;
        $godown = $godownId ? Godown::query()->find($godownId) : null;
        if ($product === null || $godown === null) {
            return [];
        }

        return collect(app(StockLedger::class)->lotsIn($product, $godown))
            ->mapWithKeys(fn (array $l) => [$l['lot_id'] => $l['number'].' — '.number_format((float) $l['kg']).' kg'])->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['fromGodown', 'toGodown', 'items.product']))
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->fontFamily('mono'),
                TextColumn::make('movement_date')->label(__('Date'))->date('d M Y')->sortable(),
                TextColumn::make('fromGodown.name')->label(__('From')),
                TextColumn::make('toGodown.name')->label(__('To')),
                TextColumn::make('products')->label(__('Products'))->wrap()
                    ->state(fn (StockMovement $record) => $record->items->map(fn (StockMovementItem $i) => $i->product->name.' '.number_format((float) $i->quantity_kg).' kg')->implode(', ')),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => __(StockMovement::STATUS_LABELS[$state] ?? $state))
                    ->color(fn (string $state) => StockMovement::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('discrepancy')->label('')->badge()->color('danger')
                    ->state(fn (StockMovement $record) => $record->items->contains('discrepancy_status', StockMovementItem::DISCREPANCY_OPEN) ? __('Discrepancy') : null),
                TextColumn::make('requester.username')->label(__('Requested by'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(Locales::options(StockMovement::STATUS_LABELS))->multiple(),
                SelectFilter::make('from_godown_id')->label(__('From godown'))->options(fn () => self::godowns()),
                SelectFilter::make('to_godown_id')->label(__('To godown'))->options(fn () => self::godowns()),
                SelectFilter::make('product')->label(__('Product'))->searchable()
                    ->options(fn () => Product::query()->where('is_stock_item', true)->orderBy('name')->pluck('name', 'id'))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->whereHas('items', fn ($q) => $q->where('product_id', $data['value'])) : $query),
                SelectFilter::make('created_by')->label(__('Requested by'))->searchable()
                    ->options(fn () => LoginAccount::query()->orderBy('username')->pluck('username', 'id')),
                Filter::make('dates')->form([DatePicker::make('from')->label(__('From')), DatePicker::make('to')->label(__('To'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('movement_date', '>=', $d))
                        ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('movement_date', '<=', $d))),
            ])
            ->actions([ViewAction::make(), PrintButton::row('stock_movement')]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->fontFamily('mono'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state) => __(StockMovement::STATUS_LABELS[$state] ?? $state))
                    ->color(fn (string $state) => StockMovement::STATUS_COLORS[$state] ?? 'gray'),
                TextEntry::make('movement_date')->label(__('Date'))->date('d M Y'),
                TextEntry::make('reason')->label(__('Reason'))->placeholder('—'),
                TextEntry::make('fromGodown.name')->label(__('From godown')),
                TextEntry::make('toGodown.name')->label(__('To godown')),
                TextEntry::make('requester.username')->label(__('Requested by'))->placeholder('—'),
                TextEntry::make('approver.username')->label(__('Approved by'))->placeholder('—'),
                TextEntry::make('dispatched_at')->label(__('Dispatched'))->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('received_at')->label(__('Received'))->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('decision_note')->label(__('Decision note'))->placeholder('—')->columnSpan(2),
                TextEntry::make('remarks')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('Products'))->description(__('Dispatched = received + damaged + short + still on the road. Damaged and short stay in transit until resolved.'))->schema([
                RepeatableEntry::make('items')->hiddenLabel()->columns(8)->schema([
                    TextEntry::make('product.name')->label(__('Product')),
                    TextEntry::make('lot.number')->label(__('Lot'))->placeholder('—'),
                    TextEntry::make('quantity_kg')->label(__('Asked (kg)'))->fontFamily('mono'),
                    TextEntry::make('dispatched_kg')->label(__('Dispatched (kg)'))->fontFamily('mono'),
                    TextEntry::make('received_kg')->label(__('Received (kg)'))->fontFamily('mono'),
                    TextEntry::make('damaged_kg')->label(__('Damaged (kg)'))->fontFamily('mono'),
                    TextEntry::make('shortage_kg')->label(__('Short (kg)'))->fontFamily('mono'),
                    TextEntry::make('discrepancy_status')->label(__('Discrepancy'))->badge()
                        ->formatStateUsing(fn (string $state) => __(['none' => 'None', 'open' => 'Open', 'written_off' => 'Written off', 'returned' => 'Returned to source', 'accepted' => 'Accepted'][$state] ?? $state))
                        ->color(fn (string $state) => match ($state) {
                            'open' => 'danger', 'none' => 'gray', default => 'success',
                        }),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockMovements::route('/'),
            'create' => Pages\CreateStockMovement::route('/new'),
            'view' => Pages\ViewStockMovement::route('/{record}'),
            'edit' => Pages\EditStockMovement::route('/{record}/edit'),
        ];
    }
}
