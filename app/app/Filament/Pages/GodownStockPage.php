<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Accounts\StockValuation;
use App\Domain\Inventory\GodownTypes;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockMovements;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\StockBalanceResource;
use App\Filament\Resources\Inventory\StockEntryResource;
use App\Filament\Support\Units;
use App\Models\Inventory\StockBalance;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Support\Locales;
use App\Support\Values\Money;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * One godown's stock: each product with what is on hand, reserved by approved transfers, available,
 * on the road towards it, its paddy lots and (for those who see costs) its value. Every figure comes
 * from the stock ledger.
 */
class GodownStockPage extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesLabels;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Stock & production';

    protected static ?string $navigationLabel = 'Godown stock';

    protected static ?string $title = 'Godown stock';

    protected static ?string $slug = 'godown-stock';

    protected static ?int $navigationSort = 11;

    protected static string $view = 'filament.pages.godown-stock';

    #[Url]
    public ?string $godown = null;

    public static function canAccess(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('stock.view');
    }

    public function mount(): void
    {
        $this->godown ??= Godown::query()->where('status', 'active')->where('is_system', false)->orderBy('code')->value('id');
    }

    /** @return array<string, string> */
    public function godownOptions(): array
    {
        return Godown::query()->orderBy('is_system')->orderBy('code')->get()
            ->mapWithKeys(fn (Godown $g) => [$g->id => "{$g->code} — {$g->name}".($g->status !== 'active' ? ' ('.__('inactive').')' : '')])->all();
    }

    public function updatedGodown(): void
    {
        $this->resetTable();
    }

    public function current(): ?Godown
    {
        return $this->godown ? Godown::query()->find($this->godown) : null;
    }

    /** @return array{products: int, kg: string, capacity: string|null, used_pct: string|null} */
    public function totals(): array
    {
        $g = $this->current();
        $kg = (string) (StockBalance::query()->where('godown_id', $this->godown)->sum('quantity_kg') ?: '0');
        $products = StockBalance::query()->where('godown_id', $this->godown)->where('quantity_kg', '<>', 0)->count();
        $capacity = $g?->capacity_kg;

        return [
            'products' => $products,
            'kg' => bcadd($kg, '0', 3),
            'capacity' => $capacity,
            'used_pct' => $capacity !== null && bccomp((string) $capacity, '0', 3) > 0 ? bcdiv(bcmul($kg, '100', 4), (string) $capacity, 1) : null,
        ];
    }

    public function seesValue(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && ($me->hasPermission('ledger.view') || $me->hasPermission('production.cost.view'));
    }

    public function table(Table $table): Table
    {
        $moves = app(StockMovements::class);
        $ledger = app(StockLedger::class);
        $valuation = app(StockValuation::class);

        return $table
            ->query(fn () => StockBalance::query()->with(['product', 'godown'])
                ->join('products', 'products.id', '=', 'stock_balances.product_id')
                ->select('stock_balances.*', 'products.category as product_category', 'products.name as product_name', 'products.code as product_code')
                ->where('stock_balances.godown_id', $this->godown))
            ->columns([
                TextColumn::make('product_name')->label(__('Product'))->searchable(['products.name', 'products.code'])->sortable()
                    ->description(fn (StockBalance $record) => $record->getAttribute('product_code')),
                TextColumn::make('product_category')->label(__('Category'))->badge()
                    ->formatStateUsing(fn (?string $state) => __(StockBalanceResource::CATEGORY_LABELS[$state] ?? (string) $state)),
                TextColumn::make('quantity_kg')->label(__('On hand (kg)'))->alignEnd()->fontFamily('mono')->sortable(),
                TextColumn::make('reserved')->label(__('Reserved (kg)'))->alignEnd()->fontFamily('mono')
                    ->state(fn (StockBalance $record) => $moves->reservedKg($record->product_id, $record->godown_id))
                    ->color(fn (string $state) => bccomp($state, '0', 3) > 0 ? 'warning' : 'gray'),
                TextColumn::make('available')->label(__('Available (kg)'))->alignEnd()->fontFamily('mono')->weight('bold')
                    ->state(fn (StockBalance $record) => bcsub((string) $record->quantity_kg, $moves->reservedKg($record->product_id, $record->godown_id), 3)),
                TextColumn::make('in_transit')->label(__('On the way here (kg)'))->alignEnd()->fontFamily('mono')
                    ->state(fn (StockBalance $record) => $moves->inTransitTo($record->product_id, $record->godown_id))
                    ->color(fn (string $state) => bccomp($state, '0', 3) > 0 ? 'info' : 'gray'),
                TextColumn::make('maund')->label(__('Maund'))->alignEnd()->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (StockBalance $record) => Units::kgToMaund($record->quantity_kg)),
                TextColumn::make('lots')->label(__('Paddy lots'))->wrap()
                    ->state(fn (StockBalance $record) => $record->getAttribute('product_category') === 'paddy'
                        ? collect($ledger->lotsIn($record->product, $record->godown))->map(fn (array $l) => $l['number'].': '.number_format((float) $l['kg']).' kg')->implode(' · ') ?: '—'
                        : '—'),
                TextColumn::make('value')->label(__('Value (Rs)'))->alignEnd()->fontFamily('mono')
                    ->visible(fn () => $this->seesValue())
                    ->state(fn (StockBalance $record) => Money::paise((int) round((float) bcmul((string) $record->quantity_kg, $valuation->averageOf($record->product_id), 4)))->grouped()),
            ])
            ->defaultSort('product_name')
            ->filters([
                SelectFilter::make('category')->label(__('Category'))->options(Locales::options(StockBalanceResource::CATEGORY_LABELS))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->where('products.category', $data['value']) : $query),
                SelectFilter::make('with_stock')->label(__('Show'))->options(['1' => __('Only with stock'), '0' => __('All products ever held')])->default('1')
                    ->query(fn (Builder $query, array $data) => ($data['value'] ?? '1') === '1' ? $query->where('stock_balances.quantity_kg', '<>', 0) : $query),
            ])
            ->actions([
                Action::make('ledger')->label(__('Movements'))->icon('heroicon-o-list-bullet')->color('gray')
                    ->url(fn (StockBalance $record) => StockEntryResource::getUrl('index', ['tableFilters' => [
                        'product_id' => ['value' => $record->product_id], 'godown_id' => ['value' => $record->godown_id],
                    ]])),
            ])
            ->emptyStateHeading(__('No stock in this godown'))
            ->emptyStateDescription(__('Stock arrives by receiving, transfers and production output.'));
    }

    public function typeName(?Godown $g): string
    {
        return $g ? app(GodownTypes::class)->name($g->type) : '';
    }
}
