<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory;

use App\Domain\Inventory\PaddyLots;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Inventory\PaddyLotResource\Pages;
use App\Filament\Resources\Production\ProductionBatchResource;
use App\Models\Inventory\PaddyLot;
use App\Models\Masters\Party;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Support\TenantFeatureFlags;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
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
 * Paddy lots: one per receipt of paddy, followed through every godown and transfer into the batches
 * that milled it (traceability from the gate to the finished stock).
 */
class PaddyLotResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = PaddyLot::class;

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?string $navigationIcon = 'heroicon-o-finger-print';

    protected static ?string $navigationGroup = 'Stock & production';

    protected static ?string $navigationLabel = 'Paddy lots';

    protected static ?string $modelLabel = 'paddy lot';

    protected static ?string $slug = 'paddy-lots';

    protected static ?int $navigationSort = 25;

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'vehicle_number'];
    }

    public static function table(Table $table): Table
    {
        $lots = app(PaddyLots::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['product', 'party', 'godown']))
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->fontFamily('mono'),
                TextColumn::make('received_at')->label(__('Received'))->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('product.name')->label(__('Paddy')),
                TextColumn::make('party.name')->label(__('Supplier'))->placeholder('—')->searchable(),
                TextColumn::make('vehicle_number')->label(__('Vehicle'))->placeholder('—')->searchable()->toggleable(),
                TextColumn::make('received_kg')->label(__('Received (kg)'))->alignEnd()->fontFamily('mono')->sortable(),
                TextColumn::make('moisture_percent')->hidden(fn () => TenantFeatureFlags::hidesLabTests())->label(__('Moisture %'))->alignEnd()->placeholder('—'),
                TextColumn::make('quality')->hidden(fn () => TenantFeatureFlags::hidesLabTests())->label(__('Quality'))->placeholder('—')->toggleable(),
                TextColumn::make('remaining')->label(__('In stock (kg)'))->alignEnd()->fontFamily('mono')->weight('bold')
                    ->state(fn (PaddyLot $record) => $lots->trace($record)['in_stock_kg']),
                TextColumn::make('consumed')->label(__('Milled (kg)'))->alignEnd()->fontFamily('mono')
                    ->state(fn (PaddyLot $record) => $lots->trace($record)['consumed_kg']),
            ])
            ->defaultSort('received_at', 'desc')
            ->filters([
                SelectFilter::make('product_id')->label(__('Paddy'))->options(fn () => Product::query()->where('category', 'paddy')->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('party_id')->label(__('Supplier'))->searchable()->options(fn () => Party::query()->orderBy('name')->limit(500)->pluck('name', 'id')),
                Filter::make('received')->form([
                    DatePicker::make('from')->label(__('From')),
                    DatePicker::make('to')->label(__('To')),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->where('received_at', '>=', $d))
                    ->when($data['to'] ?? null, fn ($q, $d) => $q->where('received_at', '<', CarbonImmutable::parse($d)->addDay()))),
            ])
            ->actions([ViewAction::make()->label(__('Trace'))]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $trace = fn (PaddyLot $record) => app(PaddyLots::class)->trace($record);

        return $infolist->schema([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->fontFamily('mono'),
                TextEntry::make('product.name')->label(__('Paddy')),
                TextEntry::make('party.name')->label(__('Supplier'))->placeholder('—'),
                TextEntry::make('received_at')->label(__('Received'))->dateTime('d M Y H:i'),
                TextEntry::make('received_kg')->label(__('Received (kg)'))->fontFamily('mono'),
                TextEntry::make('godown.name')->label(__('First stored in')),
                TextEntry::make('moisture_percent')->hidden(fn () => TenantFeatureFlags::hidesLabTests())->label(__('Moisture %'))->placeholder('—'),
                TextEntry::make('quality')->hidden(fn () => TenantFeatureFlags::hidesLabTests())->label(__('Quality'))->placeholder('—'),
                TextEntry::make('vehicle_number')->label(__('Vehicle'))->placeholder('—'),
                TextEntry::make('rate')->label(__('Rate (Rs / kg)'))->placeholder('—')
                    ->state(fn (PaddyLot $record) => $record->rate_paise_per_kg !== null ? number_format($record->rate_paise_per_kg / 100, 2) : null),
                TextEntry::make('in_stock')->label(__('Still in stock (kg)'))->fontFamily('mono')->weight('bold')->state(fn (PaddyLot $record) => $trace($record)['in_stock_kg']),
                TextEntry::make('consumed')->label(__('Milled (kg)'))->fontFamily('mono')->state(fn (PaddyLot $record) => $trace($record)['consumed_kg']),
            ]),
            Section::make(__('Where it is now'))->schema([
                RepeatableEntry::make('in_stock_rows')->hiddenLabel()->columns(2)->state(fn (PaddyLot $record) => $trace($record)['in_stock'])
                    ->schema([TextEntry::make('godown')->label(__('Godown')), TextEntry::make('kg')->label('kg')->fontFamily('mono')]),
            ]),
            Section::make(__('Milled in batches'))->schema([
                RepeatableEntry::make('batch_rows')->hiddenLabel()->columns(2)->state(fn (PaddyLot $record) => $trace($record)['batches'])
                    ->schema([
                        TextEntry::make('number')->label(__('Batch'))
                            ->url(fn ($state, $record) => ($b = ProductionBatch::query()->where('number', $state)->first()) ? ProductionBatchResource::getUrl('view', ['record' => $b]) : null),
                        TextEntry::make('kg')->label('kg')->fontFamily('mono'),
                    ]),
            ]),
            Section::make(__('Every movement of this lot'))->collapsible()->schema([
                RepeatableEntry::make('moves')->hiddenLabel()->columns(5)->state(fn (PaddyLot $record) => $trace($record)['moves'])
                    ->schema([
                        TextEntry::make('at')->label(__('When')),
                        TextEntry::make('movement')->label(__('Movement'))->badge(),
                        TextEntry::make('godown')->label(__('Godown')),
                        TextEntry::make('kg')->label('kg')->fontFamily('mono')->color(fn (?string $state) => str_starts_with((string) $state, '-') ? 'danger' : 'success'),
                        TextEntry::make('note')->label(__('Reference'))->placeholder('—'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaddyLots::route('/'),
            'view' => Pages\ViewPaddyLot::route('/{record}'),
        ];
    }
}
