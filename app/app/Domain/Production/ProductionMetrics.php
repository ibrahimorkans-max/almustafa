<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Inventory\GodownTypes;
use App\Domain\Tenancy\TenantContext;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockEntry;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Production figures from the stock ledger and the batches — nothing is typed in or estimated. Used by
 * the production dashboard, the production reports and the API.
 *
 * Filters: from / to (dates, Pakistan time), godown_id, product_id (a paddy for consumption, any product
 * for output), supplier_id (paddy lots of that supplier), batch_id.
 */
final class ProductionMetrics
{
    /** @var array{from: CarbonImmutable, to: CarbonImmutable, godown_id: ?string, product_id: ?string, supplier_id: ?string, batch_id: ?string} */
    private array $f;

    /** @param  array<string, mixed>  $filters */
    public function __construct(array $filters = [])
    {
        $tz = 'Asia/Karachi';
        $this->f = [
            'from' => CarbonImmutable::parse((string) ($filters['from'] ?? now($tz)->subDays(29)->toDateString()), $tz)->startOfDay(),
            'to' => CarbonImmutable::parse((string) ($filters['to'] ?? now($tz)->toDateString()), $tz)->endOfDay(),
            'godown_id' => filled($filters['godown_id'] ?? null) ? (string) $filters['godown_id'] : null,
            'product_id' => filled($filters['product_id'] ?? null) ? (string) $filters['product_id'] : null,
            'supplier_id' => filled($filters['supplier_id'] ?? null) ? (string) $filters['supplier_id'] : null,
            'batch_id' => filled($filters['batch_id'] ?? null) ? (string) $filters['batch_id'] : null,
        ];
    }

    /** @return array<string, mixed> */
    public function kpis(): array
    {
        $paddy = $this->categoryIds('paddy');
        $received = $this->sum($this->rows([StockEntry::RECEIPT], $paddy));
        $consumed = $this->consumedKg();
        $output = $this->outputByCategory();
        $transitId = Godown::query()->where('is_system', true)->where('type', GodownTypes::TRANSIT)->value('id');
        $available = (string) (DB::table('stock_balances')->whereIn('product_id', $paddy)
            ->when($this->f['godown_id'], fn ($q, $g) => $q->where('godown_id', $g))
            ->when($transitId, fn ($q, $t) => $q->where('godown_id', '<>', $t))
            ->sum('quantity_kg') ?: '0');
        $shortGreenIds = Product::query()->whereIn('category', ['by_product', 'rice'])
            ->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%short green%'])->orWhereRaw('LOWER(name) LIKE ?', ['%short-green%']))->pluck('id')->all();
        $batches = $this->batches();

        return [
            'paddy_received_kg' => $received,
            'paddy_available_kg' => bcadd($available, '0', 3),
            'paddy_consumed_kg' => $consumed,
            'rice_kg' => $output['rice'],
            'short_green_kg' => $shortGreenIds === [] ? null : $this->sum($this->rows([StockEntry::PRODUCTION_OUTPUT, StockEntry::REVERSAL], $shortGreenIds, productionOnly: true)),
            'by_product_kg' => $output['by_product'],
            'waste_kg' => bcadd($output['recoverable_waste'], $output['waste'], 3),
            'avg_rice_recovery_pct' => Recovery::pct($output['rice'], $consumed),
            'batches' => (clone $batches)->count(),
            'pending_batches' => (clone $batches)->whereIn('status', [ProductionBatch::DRAFT, ProductionBatch::PENDING, ProductionBatch::APPROVED,
                ProductionBatch::IN_PROGRESS, ProductionBatch::COMPLETED, ProductionBatch::OPEN])->count(),
        ];
    }

    /** @return array{labels: list<string>, consumed: list<float>, rice: list<float>, rice_pct: list<float>, waste_pct: list<float>} per day */
    public function daily(): array
    {
        $paddy = $this->categoryIds('paddy');
        $day = DB::getDriverName() === 'pgsql' ? "to_char(occurred_at AT TIME ZONE 'UTC' AT TIME ZONE 'Asia/Karachi', 'YYYY-MM-DD')" : "DATE_FORMAT(CONVERT_TZ(occurred_at, '+00:00', '+05:00'), '%Y-%m-%d')";
        $consumed = $this->rows([StockEntry::PRODUCTION_ISSUE, StockEntry::REVERSAL], $paddy, productionOnly: true)
            ->selectRaw("$day AS d, -SUM(quantity_kg) AS kg")->groupBy('d')->pluck('kg', 'd');
        $byCat = $this->rows([StockEntry::PRODUCTION_OUTPUT, StockEntry::REVERSAL], productionOnly: true, outputs: true)
            ->join('products as p', 'p.id', '=', 'stock_ledger.product_id')
            ->selectRaw("$day AS d, p.category AS c, SUM(quantity_kg) AS kg")->groupBy('d', 'c')->get();
        $rice = [];
        $waste = [];
        foreach ($byCat as $r) {
            if ($r->c === 'rice') {
                $rice[$r->d] = (float) $r->kg;
            } elseif (in_array($r->c, Product::WASTE_CATEGORIES, true)) {
                $waste[$r->d] = ($waste[$r->d] ?? 0) + (float) $r->kg;
            }
        }
        $labels = [];
        $out = ['consumed' => [], 'rice' => [], 'rice_pct' => [], 'waste_pct' => []];
        for ($d = $this->f['from']; $d->lessThanOrEqualTo($this->f['to']); $d = $d->addDay()) {
            $k = $d->toDateString();
            $labels[] = $d->format('d M');
            $c = (float) ($consumed[$k] ?? 0);
            $out['consumed'][] = round($c, 3);
            $out['rice'][] = round($rice[$k] ?? 0, 3);
            $out['rice_pct'][] = $c > 0 ? round(($rice[$k] ?? 0) * 100 / $c, 2) : 0;
            $out['waste_pct'][] = $c > 0 ? round(($waste[$k] ?? 0) * 100 / $c, 2) : 0;
        }

        return ['labels' => $labels] + $out;
    }

    /** @return array<string, float> product name => kg produced */
    public function byProduct(): array
    {
        return $this->rows([StockEntry::PRODUCTION_OUTPUT, StockEntry::REVERSAL], productionOnly: true, outputs: true)
            ->join('products as p', 'p.id', '=', 'stock_ledger.product_id')
            ->selectRaw('p.name AS n, SUM(quantity_kg) AS kg')->groupBy('p.name')->orderByDesc('kg')
            ->pluck('kg', 'n')->map(fn ($v) => round((float) $v, 3))->filter(fn (float $v) => $v > 0)->all();
    }

    /** @return array<string, float> godown name => kg in stock now (all products, or the product filtered) */
    public function godownStock(): array
    {
        return DB::table('stock_balances as s')->join('godowns as g', 'g.id', '=', 's.godown_id')
            ->when($this->f['product_id'], fn ($q, $p) => $q->where('s.product_id', $p))
            ->when($this->f['godown_id'], fn ($q, $g) => $q->where('s.godown_id', $g))
            ->where('s.entity_id', app(TenantContext::class)->requireEntityId())
            ->selectRaw('g.name AS n, SUM(s.quantity_kg) AS kg')->groupBy('g.name')->havingRaw('SUM(s.quantity_kg) <> 0')->orderByDesc('kg')
            ->pluck('kg', 'n')->map(fn ($v) => round((float) $v, 3))->all();
    }

    /**
     * Batches finished in the period with their weight account (closed direct batches and posted ones).
     *
     * @return list<array{id: string, number: string, date: string, paddy: string, input_kg: string, rice_kg: string, by_product_kg: string, waste_kg: string, moisture_kg: string, process_loss_kg: string, rice_pct: string, by_product_pct: string, waste_pct: string, process_loss_pct: string, total_recovery_pct: string, status: string}>
     */
    public function batchRows(): array
    {
        $rows = [];
        $batches = $this->batches()->whereIn('status', [ProductionBatch::CLOSED, ProductionBatch::POSTED])->with('paddy')->orderBy('closed_at')->get();
        $categories = Product::query()->pluck('category', 'id')->all();
        foreach ($batches as $b) {
            $snap = (array) $b->yield_snapshot;
            $outputs = array_map(fn (array $r) => (string) $r['kg'], array_filter((array) ($snap['outturn'] ?? []), 'is_array'));
            $r = Recovery::of((string) ($snap['input_kg'] ?? $b->input_kg), $outputs, $categories, (string) ($snap['moisture_kg'] ?? '0'));
            $rows[] = ['id' => $b->id, 'number' => $b->number, 'date' => $b->closed_at?->timezone('Asia/Karachi')->format('d M Y') ?? '', 'paddy' => (string) $b->paddy?->name,
                'status' => ProductionBatch::STATUS_LABELS[$b->status] ?? $b->status] + $r;
        }

        return $rows;
    }

    /** kg of paddy consumed in the period (issues less reversals of issues). */
    public function consumedKg(): string
    {
        return $this->sum($this->rows([StockEntry::PRODUCTION_ISSUE, StockEntry::REVERSAL], $this->categoryIds('paddy'), productionOnly: true), true);
    }

    /** @return array{rice: string, by_product: string, recoverable_waste: string, waste: string} */
    public function outputByCategory(): array
    {
        $out = ['rice' => '0.000', 'by_product' => '0.000', 'recoverable_waste' => '0.000', 'waste' => '0.000'];
        $rows = $this->rows([StockEntry::PRODUCTION_OUTPUT, StockEntry::REVERSAL], productionOnly: true, outputs: true)
            ->join('products as p', 'p.id', '=', 'stock_ledger.product_id')
            ->selectRaw('p.category AS c, SUM(quantity_kg) AS kg')->groupBy('p.category')->get();
        foreach ($rows as $r) {
            if (isset($out[$r->c])) {
                $out[$r->c] = bcadd((string) $r->kg, '0', 3);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> the filters in force (for report subtitles) */
    public function filters(): array
    {
        return $this->f;
    }

    // ------------------------------------------------------------------ internals

    /**
     * Ledger rows of the period. productionOnly: rows made by production logs (so a reversal of a gate
     * receipt is not counted as production). outputs: only rows of output products.
     *
     * @param  list<string>  $movements
     * @param  list<string>|null  $productIds
     */
    private function rows(array $movements, ?array $productIds = null, bool $productionOnly = false, bool $outputs = false): QueryBuilder
    {
        $q = DB::table('stock_ledger')
            ->where('stock_ledger.entity_id', app(TenantContext::class)->requireEntityId())
            ->whereIn('stock_ledger.movement', $movements)
            ->whereBetween('stock_ledger.occurred_at', [$this->f['from']->utc(), $this->f['to']->utc()]);
        if ($productionOnly) {
            $q->where('stock_ledger.source_type', 'production_log');
        }
        if ($productIds !== null) {
            $q->whereIn('stock_ledger.product_id', $productIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $productIds);
        }
        if ($outputs) {
            $q->whereIn('stock_ledger.product_id', Product::query()->whereIn('category', Product::OUTPUT_CATEGORIES)->select('id'));
        }
        if ($this->f['godown_id']) {
            $q->where('stock_ledger.godown_id', $this->f['godown_id']);
        }
        if ($this->f['batch_id']) {
            $q->where('stock_ledger.batch_id', $this->f['batch_id']);
        }
        if ($this->f['product_id']) {
            // A paddy narrows consumption to it and outputs to the batches that milled it; another product narrows outputs to itself.
            $category = Product::query()->whereKey($this->f['product_id'])->value('category');
            if ($category === 'paddy') {
                $q->whereIn('stock_ledger.batch_id', ProductionBatch::query()->where('paddy_product_id', $this->f['product_id'])->select('id'));
            } else {
                $q->where('stock_ledger.product_id', $this->f['product_id']);
            }
        }
        if ($this->f['supplier_id']) {
            // Batches that milled that supplier's lots.
            $lots = PaddyLot::query()->where('party_id', $this->f['supplier_id'])->select('id');
            $q->whereIn('stock_ledger.batch_id', DB::table('stock_ledger as l')->whereIn('l.lot_id', $lots)->whereNotNull('l.batch_id')->select('l.batch_id'));
        }

        return $q;
    }

    private function sum(QueryBuilder $q, bool $negate = false): string
    {
        $kg = bcadd((string) ($q->sum('stock_ledger.quantity_kg') ?: '0'), '0', 3);

        return $negate ? bcmul($kg, '-1', 3) : $kg;
    }

    /** @return list<string> */
    private function categoryIds(string $category): array
    {
        return Product::query()->where('category', $category)->pluck('id')->all();
    }

    /** @return Builder<ProductionBatch> batches opened or closed in the period */
    private function batches(): Builder
    {
        return ProductionBatch::query()
            ->where(fn ($q) => $q->whereBetween('opened_at', [$this->f['from']->utc(), $this->f['to']->utc()])->orWhereBetween('closed_at', [$this->f['from']->utc(), $this->f['to']->utc()]))
            ->when($this->f['batch_id'], fn ($q, $b) => $q->whereKey($b))
            ->when($this->f['product_id'] && Product::query()->whereKey($this->f['product_id'])->value('category') === 'paddy', fn ($q) => $q->where('paddy_product_id', $this->f['product_id']));
    }
}
