<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inventory;

use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Inventory\StockEntryResource\Pages;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockEntry;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Party;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** The stock ledger: every movement ever, append-only. Corrections show as reversal rows. */
class StockEntryResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = StockEntry::class;

    protected static ?string $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $navigationGroup = 'Stock & production';

    protected static ?string $navigationLabel = 'Stock ledger';

    protected static ?string $modelLabel = 'stock movement';

    protected static ?string $slug = 'stock-ledger';

    protected static ?int $navigationSort = 20;

    /** @var array<string, string> */
    public const MOVEMENTS = [
        'receipt' => 'Receipt (gate)', 'opening' => 'Opening stock (from paper)', 'production_issue' => 'Issued to production', 'production_output' => 'Production output',
        'transfer_out' => 'Transfer out', 'transfer_in' => 'Transfer in', 'adjustment' => 'Count adjustment',
        'reversal' => 'Reversal', 'dispatch' => 'Dispatch',
    ];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['product', 'godown', 'lot'])
                // Running balance of the product in the godown after each row (oldest first).
                ->select('stock_ledger.*')
                ->selectSub(DB::table('stock_ledger as b')->selectRaw('SUM(b.quantity_kg)')
                    ->whereColumn('b.product_id', 'stock_ledger.product_id')->whereColumn('b.godown_id', 'stock_ledger.godown_id')
                    ->where(fn ($q) => $q->whereColumn('b.occurred_at', '<', 'stock_ledger.occurred_at')
                        ->orWhere(fn ($q) => $q->whereColumn('b.occurred_at', '=', 'stock_ledger.occurred_at')->whereColumn('b.created_at', '<', 'stock_ledger.created_at'))
                        ->orWhere(fn ($q) => $q->whereColumn('b.occurred_at', '=', 'stock_ledger.occurred_at')->whereColumn('b.created_at', '=', 'stock_ledger.created_at')->whereColumn('b.id', '<=', 'stock_ledger.id'))),
                    'running_kg'))
            ->columns([
                TextColumn::make('occurred_at')->label(__('Date'))->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('movement')->label(__('Transaction type'))->badge()->formatStateUsing(fn (string $state) => __(self::MOVEMENTS[$state] ?? $state))
                    ->color(fn (string $state) => match ($state) {
                        'reversal', 'adjustment' => 'warning', 'receipt', 'production_output', 'transfer_in' => 'success', default => 'gray',
                    }),
                TextColumn::make('note')->label(__('Reference'))->limit(40)->placeholder('—')->searchable(),
                TextColumn::make('product.name')->label(__('Product')),
                TextColumn::make('lot.number')->label(__('Lot'))->placeholder('—')->toggleable(),
                TextColumn::make('godown.name')->label(__('Godown')),
                TextColumn::make('in')->label(__('Stock in (kg)'))->alignEnd()->fontFamily('mono')->color('success')
                    ->state(fn (StockEntry $record) => bccomp((string) $record->quantity_kg, '0', 3) > 0 ? (string) $record->quantity_kg : null)->placeholder(''),
                TextColumn::make('out')->label(__('Stock out (kg)'))->alignEnd()->fontFamily('mono')->color('danger')
                    ->state(fn (StockEntry $record) => bccomp((string) $record->quantity_kg, '0', 3) < 0 ? ltrim((string) $record->quantity_kg, '-') : null)->placeholder(''),
                TextColumn::make('running_kg')->label(__('Balance (kg)'))->alignEnd()->fontFamily('mono')
                    ->formatStateUsing(fn ($state) => $state === null ? '' : bcadd((string) $state, '0', 3)),
                TextColumn::make('quantity_kg')->label('kg')->alignEnd()->fontFamily('mono')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('batch')->label(__('Batch'))->toggleable(isToggledHiddenByDefault: true)->placeholder('—')
                    ->state(fn (StockEntry $record) => $record->batch_id ? ProductionBatch::query()->whereKey($record->batch_id)->value('number') : null),
                TextColumn::make('creator')->label(__('Created by'))->toggleable(isToggledHiddenByDefault: true)->placeholder('—')
                    ->state(fn (StockEntry $record) => $record->created_by ? LoginAccount::query()->whereKey($record->created_by)->value('username') : null),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->filters([
                Filter::make('dates')->form([DatePicker::make('from')->label(__('From')), DatePicker::make('to')->label(__('To'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('stock_ledger.occurred_at', '>=', CarbonImmutable::parse($d, 'Asia/Karachi')->startOfDay()))
                        ->when($data['to'] ?? null, fn ($q, $d) => $q->where('stock_ledger.occurred_at', '<', CarbonImmutable::parse($d, 'Asia/Karachi')->addDay()->startOfDay()))),
                SelectFilter::make('product_id')->label(__('Product'))->searchable()->options(fn () => Product::query()->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('godown_id')->label(__('Godown'))->options(fn () => Godown::query()->orderBy('code')->pluck('name', 'id')),
                SelectFilter::make('movement')->label(__('Transaction type'))->options(Locales::options(self::MOVEMENTS)),
                SelectFilter::make('batch_id')->label(__('Batch number'))->searchable()
                    ->options(fn () => ProductionBatch::query()->orderByDesc('opened_at')->limit(500)->pluck('number', 'id')),
                SelectFilter::make('lot_id')->label(__('Paddy lot'))->searchable()
                    ->options(fn () => PaddyLot::query()->orderByDesc('received_at')->limit(500)->pluck('number', 'id')),
                SelectFilter::make('supplier')->label(__('Supplier'))->searchable()
                    ->options(fn () => Party::query()->orderBy('name')->limit(500)->pluck('name', 'id'))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereIn('stock_ledger.lot_id', PaddyLot::query()->where('party_id', $data['value'])->select('id')) : $query),
                Filter::make('reference')->form([TextInput::make('value')->label(__('Movement / reference number'))])
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->where('stock_ledger.note', 'like', '%'.$data['value'].'%') : $query),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListStockEntries::route('/')];
    }
}
