<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Audit\AuditLogger;
use App\Domain\Shared\BusinessRuleViolation;
use App\Domain\Tenancy\TenantContext;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Support\Values\Weight;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of stock. Each movement appends a ledger row and updates the
 * product × godown balance in the same transaction, under a row lock, so concurrent
 * issues cannot both spend the same stock and the balance never goes negative.
 * Corrections are reversal rows; nothing is ever edited.
 */
final class StockLedger
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  array{source_type?: string|null, source_id?: string|null, batch_id?: string|null, reverses_id?: string|null, note?: string|null, lot_id?: string|null}  $context
     */
    public function post(Product $product, Godown $godown, Weight $quantity, string $movement, array $context = [], ?CarbonInterface $occurredAt = null): StockEntry
    {
        if (bccomp($quantity->kg, '0', 3) === 0) {
            throw new BusinessRuleViolation('A stock movement cannot be zero.');
        }
        if (! $product->is_stock_item) {
            throw new BusinessRuleViolation("{$product->name} is not a stock item.");
        }

        return DB::transaction(function () use ($product, $godown, $quantity, $movement, $context, $occurredAt): StockEntry {
            $balance = $this->lockBalance($product, $godown);
            $after = Weight::kg($balance->quantity_kg)->plus($quantity);
            if ($after->isNegative()) {
                throw new BusinessRuleViolation(sprintf(
                    'Not enough %s in %s: %s kg available, %s kg requested.',
                    $product->name, $godown->name, $balance->quantity_kg, ltrim($quantity->kg, '-'),
                ));
            }
            $lotId = $context['lot_id'] ?? null;
            if ($lotId !== null && $quantity->isNegative()) {
                $inLot = $this->lotBalance($lotId, $godown->id);
                if ($inLot->plus($quantity)->isNegative()) {
                    throw new BusinessRuleViolation(sprintf('Not enough of lot %s in %s: %s kg available, %s kg requested.',
                        (string) PaddyLot::query()->whereKey($lotId)->value('number'), $godown->name, $inLot->kg, ltrim($quantity->kg, '-')));
                }
            }

            $entry = StockEntry::query()->create([
                'product_id' => $product->id,
                'godown_id' => $godown->id,
                'quantity_kg' => $quantity->kg,
                'movement' => $movement,
                'source_type' => $context['source_type'] ?? null,
                'source_id' => $context['source_id'] ?? null,
                'batch_id' => $context['batch_id'] ?? null,
                'reverses_id' => $context['reverses_id'] ?? null,
                'note' => $context['note'] ?? null,
                'lot_id' => $lotId,
                'occurred_at' => $occurredAt ?? now(),
                'created_at' => now(),
            ]);

            $balance->quantity_kg = $after->kg;
            $balance->last_entry_id = $entry->id;
            $balance->save();

            $this->audit->record('stock.'.$movement, $entry, null, [
                'product' => $product->code, 'godown' => $godown->code, 'quantity_kg' => $quantity->kg, 'balance_kg' => $after->kg,
            ], array_filter($context));

            return $entry;
        });
    }

    /**
     * Godown → godown in one transaction (two ledger rows).
     *
     * @param  array{source_type?: string|null, source_id?: string|null, note?: string|null}  $context
     * @return array{0: StockEntry, 1: StockEntry} [out, in]
     */
    public function transfer(Product $product, Godown $from, Godown $to, Weight $quantity, array $context = []): array
    {
        if ($from->id === $to->id) {
            throw new BusinessRuleViolation('Source and destination godown are the same.');
        }

        return DB::transaction(function () use ($product, $from, $to, $quantity, $context): array {
            $pairs = [];
            foreach ($this->postFromLots($product, $from, $quantity, StockEntry::TRANSFER_OUT, $context, null, $context['lot_id'] ?? null) as $out) {
                // The same lot arrives at the other godown.
                $in = ['lot_id' => $out->lot_id] + $context;
                unset($in['no_lot']);
                $pairs[] = [$out, $this->post($product, $to, Weight::kg(ltrim((string) $out->quantity_kg, '-')), StockEntry::TRANSFER_IN, $in)];
            }

            return $pairs[0];
        });
    }

    /**
     * Takes stock out of a godown. Paddy is taken from its lots: the lot asked for, or else the oldest lot first
     * (then paddy that has no lot, such as opening stock), so every kg that leaves still says which receipt it
     * came from. Other products leave in one row.
     *
     * @param  array{source_type?: string|null, source_id?: string|null, batch_id?: string|null, note?: string|null, lot_id?: string|null}  $context
     * @return list<StockEntry> one row per lot taken from
     */
    public function postFromLots(Product $product, Godown $godown, Weight $quantity, string $movement, array $context = [], ?CarbonInterface $occurredAt = null, ?string $lotId = null): array
    {
        $quantity = Weight::kg(ltrim($quantity->kg, '-'));
        // no_lot: paddy that has no lot (opening stock) moved as such, not taken from the lots.
        $noLot = (bool) ($context['no_lot'] ?? false);
        unset($context['lot_id'], $context['no_lot']);
        if ($lotId !== null || $noLot || $product->category !== 'paddy') {
            return [$this->post($product, $godown, Weight::zero()->minus($quantity), $movement, ['lot_id' => $lotId] + $context, $occurredAt)];
        }

        return DB::transaction(function () use ($product, $godown, $quantity, $movement, $context, $occurredAt): array {
            $balance = $this->lockBalance($product, $godown);
            if (Weight::kg($balance->quantity_kg)->minus($quantity)->isNegative()) {
                throw new BusinessRuleViolation(sprintf('Not enough %s in %s: %s kg available, %s kg requested.', $product->name, $godown->name, $balance->quantity_kg, $quantity->kg));
            }
            $entries = [];
            $left = $quantity;
            foreach ($this->lotsIn($product, $godown) as $lot) {
                if (bccomp($left->kg, '0', 3) <= 0) {
                    break;
                }
                $take = bccomp($lot['kg'], $left->kg, 3) >= 0 ? $left : Weight::kg($lot['kg']);
                $entries[] = $this->post($product, $godown, Weight::zero()->minus($take), $movement, ['lot_id' => $lot['lot_id']] + $context, $occurredAt);
                $left = $left->minus($take);
            }
            if (bccomp($left->kg, '0', 3) > 0) {
                $entries[] = $this->post($product, $godown, Weight::zero()->minus($left), $movement, $context, $occurredAt);
            }

            return $entries;
        });
    }

    /** How much of a lot is in a godown now. */
    public function lotBalance(string $lotId, string $godownId): Weight
    {
        $lot = PaddyLot::query()->find($lotId);
        $godown = Godown::query()->find($godownId);
        if ($lot === null || $godown === null) {
            return Weight::zero();
        }
        foreach ($this->lotsIn($lot->product, $godown) as $row) {
            if ($row['lot_id'] === $lotId) {
                return Weight::kg($row['kg']);
            }
        }

        return Weight::zero();
    }

    /**
     * The lots of a product in a godown with stock left, oldest receipt first.
     *
     * Paddy taken out without naming a lot (a sale slip, a stock adjustment, a quick bill) is counted
     * against the oldest lots, so the lots of a godown never add up to more than its balance.
     *
     * @return list<array{lot_id: string, number: string, kg: string}>
     */
    public function lotsIn(Product $product, Godown $godown): array
    {
        $sums = StockEntry::query()->toBase()->where('product_id', $product->id)->where('godown_id', $godown->id)->whereNotNull('lot_id')
            ->groupBy('lot_id')->selectRaw('lot_id, SUM(quantity_kg) AS kg')->havingRaw('SUM(quantity_kg) > 0')->pluck('kg', 'lot_id');
        if ($sums->isEmpty()) {
            return [];
        }
        $unlotted = StockEntry::query()->where('product_id', $product->id)->where('godown_id', $godown->id)->whereNull('lot_id')->sum('quantity_kg');
        // Unlotted outflows beyond unlotted inflows came out of the lots.
        $drawn = bccomp((string) ($unlotted ?: '0'), '0', 3) < 0 ? ltrim(bcadd((string) $unlotted, '0', 3), '-') : '0';

        $rows = [];
        foreach (PaddyLot::query()->whereIn('id', $sums->keys())->orderBy('received_at')->orderBy('number')->get() as $l) {
            $kg = bcadd((string) $sums[$l->id], '0', 3);
            if (bccomp($drawn, '0', 3) > 0) {
                $take = bccomp($drawn, $kg, 3) >= 0 ? $kg : $drawn;
                $kg = bcsub($kg, $take, 3);
                $drawn = bcsub($drawn, $take, 3);
            }
            if (bccomp($kg, '0', 3) > 0) {
                $rows[] = ['lot_id' => $l->id, 'number' => $l->number, 'kg' => $kg];
            }
        }

        return $rows;
    }

    /** Correction: posts the opposite quantity referencing the original row. */
    public function reverse(StockEntry $entry, string $reason): StockEntry
    {
        if (StockEntry::query()->where('reverses_id', $entry->id)->exists()) {
            throw new BusinessRuleViolation('This stock entry was already reversed.');
        }

        return $this->post(
            $entry->product,
            $entry->godown,
            Weight::zero()->minus(Weight::kg($entry->quantity_kg)),
            StockEntry::REVERSAL,
            ['source_type' => $entry->source_type, 'source_id' => $entry->source_id, 'batch_id' => $entry->batch_id, 'reverses_id' => $entry->id, 'note' => $reason, 'lot_id' => $entry->lot_id],
        );
    }

    public function balance(Product $product, Godown $godown): Weight
    {
        $kg = StockBalance::query()->where('product_id', $product->id)->where('godown_id', $godown->id)->value('quantity_kg');

        return Weight::kg((string) ($kg ?? '0'));
    }

    /**
     * Recomputes every balance from the ledger.
     *
     * @return list<array{product_id: string, godown_id: string, balance_kg: string, ledger_kg: string}> mismatches
     */
    public function verify(): array
    {
        $ledger = StockEntry::query()->toBase()
            ->selectRaw('product_id, godown_id, SUM(quantity_kg) AS total')
            ->groupBy('product_id', 'godown_id')->get()
            ->mapWithKeys(fn (object $r) => [$r->product_id.'|'.$r->godown_id => Weight::kg(bcadd((string) $r->total, '0', 3))->kg]);

        $mismatches = [];
        $seen = [];
        foreach (StockBalance::query()->get() as $balance) {
            $key = $balance->product_id.'|'.$balance->godown_id;
            $seen[$key] = true;
            $expected = $ledger[$key] ?? '0.000';
            if (bccomp($expected, $balance->quantity_kg, 3) !== 0) {
                $mismatches[] = ['product_id' => $balance->product_id, 'godown_id' => $balance->godown_id, 'balance_kg' => $balance->quantity_kg, 'ledger_kg' => $expected];
            }
        }
        foreach ($ledger as $key => $total) {
            if (! isset($seen[$key]) && bccomp($total, '0', 3) !== 0) {
                [$p, $g] = explode('|', $key);
                $mismatches[] = ['product_id' => $p, 'godown_id' => $g, 'balance_kg' => '0.000', 'ledger_kg' => $total];
            }
        }

        return $mismatches;
    }

    private function lockBalance(Product $product, Godown $godown): StockBalance
    {
        DB::table('stock_balances')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'entity_id' => $this->tenant->requireEntityId(),
            'product_id' => $product->id,
            'godown_id' => $godown->id,
            'quantity_kg' => '0',
            'updated_at' => now(),
        ]);

        /** @var StockBalance */
        return StockBalance::query()->where('product_id', $product->id)->where('godown_id', $godown->id)->lockForUpdate()->firstOrFail();
    }
}
