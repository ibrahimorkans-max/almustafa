<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Accounts\StockValuation;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionBatchCost;
use App\Models\Production\ProductionBatchLine;

/**
 * What a batch cost and what each kg of its output cost — the same rule the stock valuation uses at
 * posting: paddy at its average cost (frozen at posting) plus the batch's own costs (labour,
 * electricity …); by-products and waste carry their value per kg (product setting); the rest is shared
 * over the rice by weight. Costing only: no voucher is made here (the costs are booked where paid).
 */
final class BatchCosting
{
    public function __construct(
        private readonly StockValuation $valuation,
        private readonly ProductionService $production,
    ) {}

    /**
     * @return array{paddy_kg: string, paddy_paise_per_kg: string, paddy_paise: int, costs: array<string, int>, other_paise: int, total_paise: int,
     *     rows: list<array{product: string, category: string, kg: string, paise_per_kg: string, total_paise: int}>, rice_paise_per_kg: string}
     */
    public function of(ProductionBatch $batch): array
    {
        [$inputKg, $outputs] = $this->quantities($batch);
        $avg = (string) ($batch->yield_snapshot['paddy_avg_paise_per_kg'] ?? $this->valuation->averageOf($batch->paddy_product_id));
        $paddyPaise = (int) round((float) bcmul($inputKg, $avg, 4));
        $costs = [];
        foreach (ProductionBatchCost::query()->where('batch_id', $batch->id)->get() as $c) {
            $costs[$c->kind] = ($costs[$c->kind] ?? 0) + $c->amount_paise;
        }
        $other = array_sum($costs);
        $total = $paddyPaise + $other;

        $products = Product::query()->whereIn('id', array_keys($outputs))->get()->keyBy('id');
        $fixed = 0;
        $riceKg = '0';
        foreach ($outputs as $productId => $kg) {
            $p = $products[$productId] ?? null;
            if (in_array($p?->category, StockValuation::FIXED_VALUE, true)) {
                $fixed += (int) round((float) bcmul($kg, (string) ($p->valuation_paise_per_kg ?? 0), 4));
            } else {
                $riceKg = bcadd($riceKg, $kg, 3);
            }
        }
        $fixed = min($fixed, $total);
        $ricePerKg = bccomp($riceKg, '0', 3) > 0 ? bcdiv((string) ($total - $fixed), $riceKg, 4) : '0';

        $rows = [];
        foreach ($outputs as $productId => $kg) {
            $p = $products[$productId] ?? null;
            $perKg = in_array($p?->category, StockValuation::FIXED_VALUE, true) ? (string) ($p->valuation_paise_per_kg ?? 0) : $ricePerKg;
            $rows[] = ['product' => (string) $p?->name, 'category' => (string) $p?->category, 'kg' => $kg, 'paise_per_kg' => $perKg,
                'total_paise' => (int) round((float) bcmul($kg, $perKg, 4))];
        }

        return [
            'paddy_kg' => $inputKg, 'paddy_paise_per_kg' => $avg, 'paddy_paise' => $paddyPaise, 'costs' => $costs, 'other_paise' => $other,
            'total_paise' => $total, 'rows' => $rows, 'rice_paise_per_kg' => $ricePerKg,
        ];
    }

    /** @return array{0: string, 1: array<string, string>} paddy kg and output kg per product */
    private function quantities(ProductionBatch $batch): array
    {
        if ($batch->isStaged() && ! $batch->isFinal() && $batch->status !== ProductionBatch::REVERSED) {
            $input = '0';
            $outputs = [];
            foreach (ProductionBatchLine::query()->where('batch_id', $batch->id)->get() as $l) {
                if ($l->kind === ProductionBatchLine::INPUT) {
                    $input = bcadd($input, (string) $l->quantity_kg, 3);
                } elseif ($l->kind === ProductionBatchLine::OUTPUT) {
                    $outputs[$l->product_id] = bcadd($outputs[$l->product_id] ?? '0', (string) $l->quantity_kg, 3);
                }
            }

            return [$input, $outputs];
        }
        $outturn = (array) ($batch->yield_snapshot['outturn'] ?? []);
        if ($outturn !== []) {
            return [(string) ($batch->yield_snapshot['input_kg'] ?? $batch->input_kg), array_map(fn (array $r) => (string) $r['kg'], array_filter($outturn, fn (array $r) => bccomp((string) $r['kg'], '0', 3) > 0))];
        }
        $net = $this->production->netQuantities($batch);

        return [(string) $batch->input_kg, $net['output']];
    }
}
