<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Documents\DocumentNumbers;
use App\Models\Gate\GateEntry;
use App\Models\Gate\LabTest;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\PaddyStockEntry;
use App\Models\Inventory\StockEntry;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Paddy lots: each receipt of paddy (a vehicle at the gate, or a paddy stock entry) becomes a lot with its
 * own number, supplier, moisture and quality. The lot is written on every stock ledger row that moves its
 * paddy, so it can be followed from the gate through godowns and transfers into the batches that milled it.
 */
final class PaddyLots
{
    public function __construct(private readonly DocumentNumbers $numbers) {}

    /** The lot of a gate receipt (made once; the same lot when asked again). */
    public function forGateEntry(GateEntry $entry, Product $product, Godown $godown, string $kg, ?CarbonInterface $at = null): ?PaddyLot
    {
        if ($product->category !== 'paddy') {
            return null;
        }
        $existing = PaddyLot::query()->where('gate_entry_id', $entry->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $lab = LabTest::query()->where('gate_entry_id', $entry->id)->latest('tested_at')->first();

        return $this->make([
            'product_id' => $product->id, 'party_id' => $entry->party_id, 'gate_entry_id' => $entry->id, 'sauda_id' => $entry->sauda_id,
            'godown_id' => $godown->id, 'received_kg' => $kg,
            'moisture_percent' => $lab?->moisture_bp !== null ? bcdiv((string) $lab->moisture_bp, '100', 2) : null,
            'quality' => $lab?->grade, 'vehicle_number' => $entry->registration_no ?? null,
            'received_at' => $at ?? now(),
        ]);
    }

    /** The lot of a paddy stock entry (made once). */
    public function forStockEntry(PaddyStockEntry $entry, ?CarbonInterface $at = null): PaddyLot
    {
        $existing = PaddyLot::query()->where('paddy_stock_entry_id', $entry->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $lab = $entry->gate_entry_id ? LabTest::query()->where('gate_entry_id', $entry->gate_entry_id)->latest('tested_at')->first() : null;
        $ratePerKg = $entry->rate_paise_per_maund !== null ? (int) round($entry->rate_paise_per_maund / 40) : null;

        return $this->make([
            'product_id' => $entry->product_id, 'party_id' => $entry->party_id, 'gate_entry_id' => $entry->gate_entry_id,
            'paddy_stock_entry_id' => $entry->id, 'sauda_id' => $entry->sauda_id, 'godown_id' => $entry->godown_id,
            'received_kg' => (string) $entry->accepted_kg,
            'moisture_percent' => $lab?->moisture_bp !== null ? bcdiv((string) $lab->moisture_bp, '100', 2) : null,
            'quality' => $lab?->grade, 'vehicle_number' => $entry->registration_no, 'rate_paise_per_kg' => $ratePerKg,
            'received_at' => $at ?? now(), 'remarks' => $entry->remarks,
        ]);
    }

    /**
     * Where a lot is now: kg in each godown, what was milled and in which batches.
     *
     * @return array{in_stock: list<array{godown: string, kg: string}>, in_stock_kg: string, consumed_kg: string, batches: list<array{number: string, kg: string, id: string}>, moves: list<array{at: string, movement: string, godown: string, kg: string, note: string|null}>}
     */
    public function trace(PaddyLot $lot): array
    {
        $rows = StockEntry::query()->with('godown')->where('lot_id', $lot->id)->orderBy('occurred_at')->orderBy('created_at')->get();
        $byGodown = [];
        $consumed = '0';
        $batches = [];
        foreach ($rows as $r) {
            $byGodown[$r->godown_id] = bcadd($byGodown[$r->godown_id] ?? '0', (string) $r->quantity_kg, 3);
            if (in_array($r->movement, [StockEntry::PRODUCTION_ISSUE], true) || ($r->movement === StockEntry::REVERSAL && $r->source_type === 'production_log')) {
                $consumed = bcsub($consumed, (string) $r->quantity_kg, 3);
                if ($r->batch_id !== null) {
                    $batches[$r->batch_id] = bcsub($batches[$r->batch_id] ?? '0', (string) $r->quantity_kg, 3);
                }
            }
        }
        $godowns = Godown::query()->whereIn('id', array_keys($byGodown))->pluck('name', 'id');
        $numbers = ProductionBatch::query()->whereIn('id', array_keys($batches))->pluck('number', 'id');
        $inStock = [];
        $total = '0';
        foreach ($byGodown as $godownId => $kg) {
            if (bccomp($kg, '0', 3) !== 0) {
                $inStock[] = ['godown' => (string) ($godowns[$godownId] ?? ''), 'kg' => $kg];
                $total = bcadd($total, $kg, 3);
            }
        }

        return [
            'in_stock' => $inStock,
            'in_stock_kg' => $total,
            'consumed_kg' => $consumed,
            'batches' => array_values(array_filter(array_map(fn (string $id, string $kg) => ['id' => $id, 'number' => (string) ($numbers[$id] ?? ''), 'kg' => $kg],
                array_keys($batches), $batches), fn (array $b) => bccomp($b['kg'], '0', 3) !== 0)),
            'moves' => $rows->map(fn (StockEntry $r) => [
                'at' => $r->occurred_at->timezone('Asia/Karachi')->format('d M Y H:i'),
                'movement' => StockEntry::MOVEMENT_LABELS[$r->movement] ?? $r->movement,
                'godown' => (string) $r->godown?->name,
                'kg' => (string) $r->quantity_kg,
                'note' => $r->note,
            ])->all(),
        ];
    }

    /**
     * Lots that went into a batch (from its stock ledger rows).
     *
     * @return list<array{lot_id: string|null, number: string, kg: string}>
     */
    public function ofBatch(ProductionBatch $batch): array
    {
        $sums = [];
        $logIds = ProductionLog::query()->where('batch_id', $batch->id)->where('kind', ProductionLog::INPUT)->pluck('id');
        foreach (StockEntry::query()->where('batch_id', $batch->id)->where('source_type', 'production_log')->whereIn('source_id', $logIds)->get() as $r) {
            $key = $r->lot_id ?? '';
            $sums[$key] = bcsub($sums[$key] ?? '0', (string) $r->quantity_kg, 3);
        }
        $numbers = PaddyLot::query()->whereIn('id', array_filter(array_keys($sums)))->pluck('number', 'id');

        return array_values(array_filter(array_map(fn ($id, $kg) => ['lot_id' => $id === '' ? null : (string) $id, 'number' => $id === '' ? 'No lot (opening / older stock)' : (string) ($numbers[$id] ?? ''), 'kg' => $kg],
            array_keys($sums), $sums), fn (array $r) => bccomp($r['kg'], '0', 3) !== 0));
    }

    /** @param  array<string, mixed>  $data */
    private function make(array $data): PaddyLot
    {
        return DB::transaction(function () use ($data): PaddyLot {
            $lot = new PaddyLot($data);
            $lot->number = $this->numbers->next(DocumentNumbers::PADDY_LOT, $lot->received_at ?? now());
            $lot->save();

            return $lot;
        });
    }
}
