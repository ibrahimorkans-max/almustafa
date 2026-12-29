<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Inventory\PaddyLots;
use App\Domain\Inventory\StockMovements;
use App\Domain\Production\BatchCosting;
use App\Domain\Production\ProductionMetrics;
use App\Domain\Production\Recovery;
use App\Domain\Shared\BusinessRuleViolation;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use App\Models\Masters\Godown;
use App\Models\Masters\Party;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Support\TenantFeatureFlags;
use App\Support\Values\Money;
use Carbon\CarbonImmutable;

/**
 * Production, godown and traceability reports (ReportCatalog category "production"). Every figure is read
 * from the stock ledger, the batches and the stock movements; ReportCatalog makes the PDF and Excel.
 */
final class ProductionReports
{
    /** key => title, all under "Production and godowns" */
    public const KEYS = [
        'daily_production' => 'Daily production',
        'batch_production' => 'Batch-wise production',
        'paddy_consumption' => 'Paddy consumption',
        'lot_traceability' => 'Paddy lot traceability',
        'product_production' => 'Product-wise production',
        'rice_recovery' => 'Rice recovery',
        'byproduct_recovery' => 'By-product recovery',
        'waste_report' => 'Waste',
        'moisture_loss' => 'Moisture loss',
        'process_loss' => 'Process loss',
        'godown_stock' => 'Godown stock',
        'godown_movement' => 'Godown movement (stock transfers)',
        'stock_ledger' => 'Stock ledger',
        'in_transit' => 'In-transit stock',
        'supplier_recovery' => 'Supplier-wise recovery',
        'mill_production' => 'Mill-wise production',
        'production_cost' => 'Production cost by batch',
    ];

    /** @return list<array<string, mixed>> printable parts */
    public function build(string $key, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $span = $from->isSameDay($to) ? $from->format('d M Y') : $from->format('d M Y').' – '.$to->format('d M Y');
        $title = self::KEYS[$key];
        $m = new ProductionMetrics(['from' => $from->toDateString(), 'to' => $to->toDateString()]);
        $n = fn ($v) => number_format((float) $v, 2);
        $kg = fn ($v) => number_format((float) $v, 0);

        switch ($key) {
            case 'daily_production':
                $d = $m->daily();
                $rows = [];
                foreach ($d['labels'] as $i => $label) {
                    if ($d['consumed'][$i] == 0 && $d['rice'][$i] == 0) {
                        continue;
                    }
                    $rows[] = [$label, $kg($d['consumed'][$i]), $kg($d['rice'][$i]), $n($d['rice_pct'][$i]), $n($d['waste_pct'][$i])];
                }
                $rows[] = ['TOTAL', $kg(array_sum($d['consumed'])), $kg(array_sum($d['rice'])), Recovery::pct((string) array_sum($d['rice']), (string) array_sum($d['consumed'])), ''];

                return [self::part($title, $span, ['Day', 'Paddy consumed (kg)', 'Rice produced (kg)', 'Rice recovery %', 'Waste %'], $rows, [1, 2, 3, 4])];

            case 'batch_production': case 'rice_recovery': case 'byproduct_recovery': case 'waste_report': case 'process_loss': case 'moisture_loss':
                $batches = $m->batchRows();
                [$cols, $map, $right] = match ($key) {
                    'batch_production' => [['Batch', 'Closed', 'Paddy', 'Input kg', 'Rice kg', 'By-products kg', 'Waste kg', 'Moisture kg', 'Process loss kg', 'Total recovery %'],
                        fn ($r) => [$r['number'], $r['date'], $r['paddy'], $kg($r['input_kg']), $kg($r['rice_kg']), $kg($r['by_product_kg']), $kg($r['waste_kg']), $kg($r['moisture_kg']), $kg($r['process_loss_kg']), $r['total_recovery_pct']],
                        [3, 4, 5, 6, 7, 8, 9]],
                    'rice_recovery' => [['Batch', 'Closed', 'Paddy', 'Input kg', 'Rice kg', 'Rice recovery %'],
                        fn ($r) => [$r['number'], $r['date'], $r['paddy'], $kg($r['input_kg']), $kg($r['rice_kg']), $r['rice_pct']], [3, 4, 5]],
                    'byproduct_recovery' => [['Batch', 'Closed', 'Paddy', 'Input kg', 'By-products kg', 'By-product recovery %', 'Recoverable waste kg'],
                        fn ($r) => [$r['number'], $r['date'], $r['paddy'], $kg($r['input_kg']), $kg($r['by_product_kg']), $r['by_product_pct'], $kg($r['recoverable_waste_kg'])], [3, 4, 5, 6]],
                    'waste_report' => [['Batch', 'Closed', 'Paddy', 'Input kg', 'Waste kg', 'Waste %'],
                        fn ($r) => [$r['number'], $r['date'], $r['paddy'], $kg($r['input_kg']), $kg($r['waste_kg']), $r['waste_pct']], [3, 4, 5]],
                    'moisture_loss' => [['Batch', 'Closed', 'Paddy', 'Input kg', 'Moisture loss kg', 'Moisture %'],
                        fn ($r) => [$r['number'], $r['date'], $r['paddy'], $kg($r['input_kg']), $kg($r['moisture_kg']), $r['moisture_pct']], [3, 4, 5]],
                    'process_loss' => [['Batch', 'Closed', 'Paddy', 'Input kg', 'Accounted kg', 'Process loss kg', 'Process loss %', 'Reason accepted'],
                        fn ($r) => [$r['number'], $r['date'], $r['paddy'], $kg($r['input_kg']), $kg($r['accounted_kg']), $kg($r['process_loss_kg']), $r['process_loss_pct'],
                            (string) ProductionBatch::query()->whereKey($r['id'])->value('loss_note')], [3, 4, 5, 6]],
                };
                $rows = array_map($map, $batches);
                $in = array_sum(array_map(fn ($r) => (float) $r['input_kg'], $batches));
                $lines = $batches === [] ? ['No batch was closed or posted in this period.'] : [sprintf('%d batches, %s kg paddy.', count($batches), number_format($in))];
                if ($key === 'waste_report') {
                    foreach ($this->outputsOf([...Product::WASTE_CATEGORIES], $m) as $name => $w) {
                        $lines[] = $name.': '.number_format($w).' kg';
                    }
                }

                return [self::part($title, $span, $cols, $rows, $right, $lines)];

            case 'paddy_consumption':
                $rows = StockEntry::query()->with(['product', 'godown', 'lot.party'])->where('source_type', 'production_log')
                    ->whereIn('movement', [StockEntry::PRODUCTION_ISSUE, StockEntry::REVERSAL])
                    ->whereIn('product_id', Product::query()->where('category', 'paddy')->select('id'))
                    ->whereBetween('occurred_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()])->orderBy('occurred_at')->get();
                $numbers = ProductionBatch::query()->whereIn('id', $rows->pluck('batch_id')->filter()->unique())->pluck('number', 'id');
                $out = $rows->map(fn (StockEntry $e) => [$e->occurred_at->timezone('Asia/Karachi')->format('d M Y H:i'), (string) ($numbers[$e->batch_id] ?? ''), $e->product->name,
                    $e->godown->name, $e->lot?->number ?? '—', $e->lot?->party?->name ?? '—', $kg(bcmul((string) $e->quantity_kg, '-1', 3))])->all();
                $out[] = ['TOTAL', '', '', '', '', '', $kg(bcmul((string) $rows->sum('quantity_kg'), '-1', 3))];

                return [self::part($title, $span, ['When', 'Batch', 'Paddy', 'From godown', 'Lot', 'Supplier', 'Consumed kg'], $out, [6])];

            case 'lot_traceability':
                $trace = app(PaddyLots::class);
                $rows = PaddyLot::query()->with(['product', 'party'])->whereBetween('received_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()])->orderBy('received_at')->get()
                    ->map(function (PaddyLot $l) use ($trace, $kg) {
                        $t = $trace->trace($l);

                        return [$l->number, $l->received_at->timezone('Asia/Karachi')->format('d M Y'), $l->product->name, $l->party?->name ?? '—', $kg($l->received_kg),
                            $l->moisture_percent ?? '—', $kg($t['in_stock_kg']), implode(', ', array_map(fn ($s) => $s['godown'].' '.number_format((float) $s['kg']), $t['in_stock'])),
                            $kg($t['consumed_kg']), implode(', ', array_map(fn ($b) => $b['number'].' ('.number_format((float) $b['kg']).')', $t['batches']))];
                    })->all();

                $cols = ['Lot', 'Received', 'Paddy', 'Supplier', 'Received kg', 'Moisture %', 'In stock kg', 'Where', 'Milled kg', 'Batches (kg)'];
                $right = [4, 5, 6, 8];
                if (TenantFeatureFlags::hidesLabTests()) {   // the lot's moisture is a lab result
                    unset($cols[5]);
                    $cols = array_values($cols);
                    $rows = array_map(function (array $r): array {
                        unset($r[5]);

                        return array_values($r);
                    }, $rows);
                    $right = [4, 5, 7];
                }

                return [self::part($title, $span, $cols, $rows, $right)];

            case 'product_production':
                $consumed = $m->consumedKg();
                $cats = Product::query()->pluck('category', 'name');
                $rows = [];
                foreach ($m->byProduct() as $name => $q) {
                    $rows[] = [$name, Product::CATEGORY_LABELS[$cats[$name] ?? ''] ?? '', $kg($q), Recovery::pct((string) $q, $consumed)];
                }

                return [self::part($title, $span, ['Product', 'Category', 'Produced kg', '% of paddy consumed'], $rows, [2, 3], ['Paddy consumed: '.number_format((float) $consumed).' kg.'])];

            case 'godown_stock':
                $moves = app(StockMovements::class);
                $rows = StockBalance::query()->with(['product', 'godown'])->where('quantity_kg', '<>', 0)->get()
                    ->sortBy(fn (StockBalance $b) => $b->godown->code.'|'.$b->product->name)
                    ->map(fn (StockBalance $b) => [$b->godown->name, $b->product->name, Product::CATEGORY_LABELS[$b->product->category] ?? $b->product->category,
                        $kg($b->quantity_kg), $kg($moves->reservedKg($b->product_id, $b->godown_id)), $kg(bcsub((string) $b->quantity_kg, $moves->reservedKg($b->product_id, $b->godown_id), 3))])->values()->all();

                return [self::part($title, 'Now ('.now('Asia/Karachi')->format('d M Y H:i').')', ['Godown', 'Product', 'Category', 'On hand kg', 'Reserved kg', 'Available kg'], $rows, [3, 4, 5])];

            case 'godown_movement':
                $rows = [];
                foreach (StockMovement::query()->with(['fromGodown', 'toGodown', 'items.product'])->whereBetween('movement_date', [$from->toDateString(), $to->toDateString()])->orderBy('movement_date')->get() as $mv) {
                    foreach ($mv->items as $i) {
                        $rows[] = [$mv->number, $mv->movement_date->format('d M Y'), $mv->fromGodown->name, $mv->toGodown->name, $i->product->name, $kg($i->quantity_kg), $kg($i->dispatched_kg),
                            $kg($i->received_kg), $kg(bcadd((string) $i->damaged_kg, (string) $i->shortage_kg, 3)), StockMovement::STATUS_LABELS[$mv->status] ?? $mv->status,
                            $i->discrepancy_status === 'none' ? '' : str_replace('_', ' ', $i->discrepancy_status)];
                    }
                }

                return [self::part($title, $span, ['Number', 'Date', 'From', 'To', 'Product', 'Asked kg', 'Dispatched kg', 'Received kg', 'Short / damaged kg', 'Status', 'Discrepancy'], $rows, [5, 6, 7, 8])];

            case 'stock_ledger':
                $q = StockEntry::query()->with(['product', 'godown', 'lot'])->whereBetween('occurred_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()])->orderBy('occurred_at')->orderBy('created_at');
                $total = (clone $q)->count();
                $rows = $q->limit(5000)->get()->map(fn (StockEntry $e) => [$e->occurred_at->timezone('Asia/Karachi')->format('d M Y H:i'), StockEntry::MOVEMENT_LABELS[$e->movement] ?? $e->movement,
                    (string) $e->note, $e->product->name, $e->lot?->number ?? '', $e->godown->name,
                    bccomp((string) $e->quantity_kg, '0', 3) > 0 ? $kg($e->quantity_kg) : '', bccomp((string) $e->quantity_kg, '0', 3) < 0 ? $kg(ltrim((string) $e->quantity_kg, '-')) : ''])->all();

                return [self::part($title, $span, ['Date', 'Transaction type', 'Reference', 'Product', 'Lot', 'Godown', 'Stock in kg', 'Stock out kg'], $rows, [6, 7],
                    $total > 5000 ? ['Showing the first 5,000 of '.number_format($total).' rows; choose a shorter period for the rest.'] : [])];

            case 'in_transit':
                $rows = StockMovementItem::query()->with(['movement.fromGodown', 'movement.toGodown', 'product', 'lot'])
                    ->whereHas('movement', fn ($q) => $q->whereIn('status', [StockMovement::DISPATCHED, StockMovement::PARTIAL, StockMovement::RECEIVED]))->get()
                    ->filter(fn (StockMovementItem $i) => bccomp($i->onTheRoadKg(), '0', 3) > 0 || $i->discrepancy_status === StockMovementItem::DISCREPANCY_OPEN)
                    ->map(fn (StockMovementItem $i) => [$i->movement->number, $i->movement->dispatched_at?->timezone('Asia/Karachi')->format('d M Y') ?? '', $i->movement->fromGodown->name,
                        $i->movement->toGodown->name, $i->product->name, $i->lot?->number ?? '', $kg($i->onTheRoadKg()), $kg(bcadd((string) $i->damaged_kg, (string) $i->shortage_kg, 3)),
                        $i->discrepancy_status === 'open' ? 'open discrepancy' : ''])->values()->all();

                return [self::part($title, 'Now ('.now('Asia/Karachi')->format('d M Y H:i').')', ['Movement', 'Dispatched', 'From', 'To', 'Product', 'Lot', 'On the road kg', 'Short / damaged kg', 'Note'], $rows, [6, 7])];

            case 'supplier_recovery':
                return [self::part($title, $span, ['Supplier', 'Lots milled', 'Paddy milled kg', 'Rice kg (share)', 'Rice recovery %', 'Total recovery %'], $this->supplierRecovery($m), [1, 2, 3, 4, 5],
                    ['Each batch\'s outputs are shared over its paddy lots by weight.'])];

            case 'mill_production':
                $by = [];
                foreach ($m->batchRows() as $r) {
                    $unit = (string) (ProductionBatch::query()->whereKey($r['id'])->value('line') ?: 'Main');
                    foreach (['input_kg', 'rice_kg', 'by_product_kg', 'waste_kg', 'process_loss_kg'] as $f) {
                        $by[$unit][$f] = bcadd($by[$unit][$f] ?? '0', $r[$f], 3);
                    }
                    $by[$unit]['n'] = ($by[$unit]['n'] ?? 0) + 1;
                }
                $rows = [];
                foreach ($by as $unit => $x) {
                    $rows[] = [$unit, (string) $x['n'], $kg($x['input_kg']), $kg($x['rice_kg']), $kg($x['by_product_kg']), $kg($x['waste_kg']), $kg($x['process_loss_kg']), Recovery::pct($x['rice_kg'], $x['input_kg'])];
                }

                return [self::part($title, $span, ['Mill / unit', 'Batches', 'Paddy kg', 'Rice kg', 'By-products kg', 'Waste kg', 'Process loss kg', 'Rice recovery %'], $rows, [1, 2, 3, 4, 5, 6, 7],
                    ['For this mill (company). Other mills: switch company and run the report there, or use "all firms".'])];

            case 'production_cost':
                $costing = app(BatchCosting::class);
                $rows = [];
                foreach ($m->batchRows() as $r) {
                    $c = $costing->of(ProductionBatch::query()->findOrFail($r['id']));
                    $rows[] = [$r['number'], $r['date'], $kg($c['paddy_kg']), Money::paise($c['paddy_paise'])->grouped(), Money::paise($c['other_paise'])->grouped(),
                        Money::paise($c['total_paise'])->grouped(), number_format((float) $c['rice_paise_per_kg'] / 100, 2)];
                }

                return [self::part($title, $span, ['Batch', 'Closed', 'Paddy kg', 'Paddy cost (Rs)', 'Other costs (Rs)', 'Total cost (Rs)', 'Rice cost / kg (Rs)'], $rows, [2, 3, 4, 5, 6])];
        }

        throw new BusinessRuleViolation("Unknown report {$key}.");
    }

    /** @return array<string, float> product name => kg, outputs of these categories in the period */
    private function outputsOf(array $categories, ProductionMetrics $m): array
    {
        $names = Product::query()->whereIn('category', $categories)->pluck('name')->all();

        return array_intersect_key($m->byProduct(), array_flip($names));
    }

    /** @return list<list<string>> */
    private function supplierRecovery(ProductionMetrics $m): array
    {
        $lots = app(PaddyLots::class);
        $acc = [];
        foreach ($m->batchRows() as $r) {
            $batch = ProductionBatch::query()->findOrFail($r['id']);
            $input = (float) $r['input_kg'];
            if ($input <= 0) {
                continue;
            }
            foreach ($lots->ofBatch($batch) as $lot) {
                $share = (float) $lot['kg'] / $input;
                $party = $lot['lot_id'] ? (PaddyLot::query()->whereKey($lot['lot_id'])->value('party_id') ?? '') : '';
                $acc[$party]['lots'][$lot['lot_id'] ?? 'none'] = true;
                $acc[$party]['kg'] = ($acc[$party]['kg'] ?? 0) + (float) $lot['kg'];
                $acc[$party]['rice'] = ($acc[$party]['rice'] ?? 0) + (float) $r['rice_kg'] * $share;
                $acc[$party]['sell'] = ($acc[$party]['sell'] ?? 0) + ((float) $r['rice_kg'] + (float) $r['by_product_kg'] + (float) $r['recoverable_waste_kg']) * $share;
            }
        }
        $names = Party::query()->whereIn('id', array_filter(array_keys($acc)))->pluck('name', 'id');
        $rows = [];
        foreach ($acc as $party => $x) {
            $rows[] = [$party === '' ? 'No supplier (opening / older stock)' : (string) ($names[$party] ?? ''), (string) count($x['lots']), number_format($x['kg']),
                number_format($x['rice']), number_format($x['kg'] > 0 ? $x['rice'] * 100 / $x['kg'] : 0, 2), number_format($x['kg'] > 0 ? $x['sell'] * 100 / $x['kg'] : 0, 2)];
        }

        return $rows;
    }

    /** @return array{title: string, subtitle: string, columns: list<string>, rows: list<list<string>>, right: list<int>, lines: list<string>} */
    private static function part(string $title, string $subtitle, array $columns, array $rows, array $right = [], array $lines = []): array
    {
        $rows = array_map(fn (array $r) => array_map(fn ($v) => (string) $v, array_values($r)), $rows);

        return compact('title', 'subtitle', 'columns', 'rows', 'right', 'lines');
    }
}
