<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Approvals\SelfApproval;
use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\ActorContext;
use App\Domain\Documents\DocumentNumbers;
use App\Domain\Shared\BusinessRuleViolation;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use App\Models\Inventory\StockMovementReceipt;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Support\Values\Weight;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Stock moved between godowns, with approval and a record of what really arrived:
 *
 *   draft → pending approval → approved (the quantity is reserved) → dispatched (out of the source godown
 *   into the mill's "In transit" godown) → partially received / received (into the destination).
 *
 * What arrives damaged, or is found missing when receiving is closed, stays in transit as an open
 * discrepancy — nothing is added or removed silently — until an approver (not the receiver) writes it off,
 * sends it back to the source or accepts it into the destination. Every quantity moves through the stock
 * ledger, so balances, lots and the ledger always agree.
 *
 * Rights: requisition.create to make, dispatch and receive; requisition.approve to approve, reject and
 * resolve discrepancies (never one's own).
 */
final class StockMovements
{
    private const KG = '/^\d{1,12}(\.\d{1,3})?$/';

    public function __construct(
        private readonly StockLedger $stock,
        private readonly DocumentNumbers $numbers,
        private readonly GodownTypes $types,
        private readonly ActorContext $actor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{product_id: string, quantity_kg: string, lot_id?: string|null, note?: string|null}>  $items
     */
    public function create(Godown $from, Godown $to, array $items, ?CarbonInterface $date = null, ?string $reason = null, ?string $remarks = null, bool $submit = false): StockMovement
    {
        $this->require('requisition.create');

        return DB::transaction(function () use ($from, $to, $items, $date, $reason, $remarks, $submit): StockMovement {
            $this->assertRoute($from, $to);
            $movement = new StockMovement([
                'movement_date' => ($date ?? now('Asia/Karachi'))->toDateString(),
                'from_godown_id' => $from->id, 'to_godown_id' => $to->id,
                'reason' => self::text($reason, 160), 'remarks' => self::text($remarks, 2000),
            ]);
            $movement->number = $this->numbers->next(DocumentNumbers::STOCK_MOVEMENT, $date);
            $movement->save();
            $this->writeItems($movement, $from, $to, $items);
            $this->audit->record('stock_movement.created', $movement, null, ['number' => $movement->number, 'items' => count($items)]);

            return $submit ? $this->submit($movement) : $movement->refresh();
        });
    }

    /**
     * A draft may still be changed: route, date, reason and the items (replaced as a whole).
     *
     * @param  list<array{product_id: string, quantity_kg: string, lot_id?: string|null, note?: string|null}>  $items
     */
    public function update(StockMovement $movement, Godown $from, Godown $to, array $items, ?CarbonInterface $date = null, ?string $reason = null, ?string $remarks = null): StockMovement
    {
        $this->require('requisition.create');

        return DB::transaction(function () use ($movement, $from, $to, $items, $date, $reason, $remarks): StockMovement {
            $movement = $this->lock($movement, StockMovement::DRAFT);
            $this->assertRoute($from, $to);
            $movement->fill([
                'movement_date' => ($date ?? $movement->movement_date)->toDateString(),
                'from_godown_id' => $from->id, 'to_godown_id' => $to->id,
                'reason' => self::text($reason, 160), 'remarks' => self::text($remarks, 2000),
            ])->save();
            $movement->items()->delete();
            $this->writeItems($movement, $from, $to, $items);

            return $movement->refresh();
        });
    }

    /** Sends a draft for approval. Each item must be in stock (less what other approved movements hold). */
    public function submit(StockMovement $movement): StockMovement
    {
        $this->require('requisition.create');

        return DB::transaction(function () use ($movement): StockMovement {
            $movement = $this->lock($movement, StockMovement::DRAFT);
            $this->assertAvailable($movement);
            $movement->forceFill(['status' => StockMovement::PENDING, 'submitted_at' => now()])->save();

            return $movement;
        });
    }

    /** Approves (not one's own): the quantities are now reserved in the source godown. */
    public function approve(StockMovement $movement, ?string $note = null): StockMovement
    {
        $this->require('requisition.approve');

        return DB::transaction(function () use ($movement, $note): StockMovement {
            $movement = $this->lock($movement, StockMovement::PENDING);
            $this->assertNotOwn($movement->created_by, 'You cannot approve your own stock movement.');
            $this->assertAvailable($movement);
            $movement->forceFill(['status' => StockMovement::APPROVED, 'approved_by' => $this->actor->accountId(), 'approved_at' => now(),
                'decision_note' => self::text($note, 2000)])->save();
            $this->audit->record('stock_movement.approved', $movement, null, ['number' => $movement->number]);

            return $movement;
        });
    }

    public function reject(StockMovement $movement, string $note): StockMovement
    {
        $this->require('requisition.approve');
        self::reason($note);

        return DB::transaction(function () use ($movement, $note): StockMovement {
            $movement = $this->lock($movement, StockMovement::PENDING);
            $this->assertNotOwn($movement->created_by, 'You cannot decide your own stock movement.');
            $movement->forceFill(['status' => StockMovement::REJECTED, 'approved_by' => $this->actor->accountId(), 'approved_at' => now(),
                'decision_note' => trim($note)])->save();
            $this->audit->record('stock_movement.rejected', $movement, null, ['number' => $movement->number], ['reason' => trim($note)]);

            return $movement;
        });
    }

    /** Withdraws a movement before anything was dispatched (by its maker or an approver). */
    public function cancel(StockMovement $movement, string $note): StockMovement
    {
        self::reason($note);

        return DB::transaction(function () use ($movement, $note): StockMovement {
            $movement = $this->lock($movement, StockMovement::DRAFT, StockMovement::PENDING, StockMovement::APPROVED);
            if ($movement->created_by !== $this->actor->accountId() && ! $this->can('requisition.approve')) {
                throw new BusinessRuleViolation('Only the maker or an approver can cancel this stock movement.');
            }
            $movement->forceFill(['status' => StockMovement::CANCELLED, 'decision_note' => trim($note)])->save();
            $this->audit->record('stock_movement.cancelled', $movement, null, ['number' => $movement->number], ['reason' => trim($note)]);

            return $movement;
        });
    }

    /**
     * Loads the approved stock: it leaves the source godown and is in transit until received. Less than
     * approved may be sent ($quantities item id => kg); what is not sent is released.
     *
     * @param  array<string, string>  $quantities
     */
    public function dispatch(StockMovement $movement, array $quantities = [], ?string $note = null): StockMovement
    {
        $this->require('requisition.create');

        return DB::transaction(function () use ($movement, $quantities, $note): StockMovement {
            $movement = $this->lock($movement, StockMovement::APPROVED);
            $transit = $this->types->transitGodown();
            $sent = Weight::zero();
            foreach ($movement->items as $item) {
                $kg = (string) ($quantities[$item->id] ?? $item->quantity_kg);
                if (! preg_match(self::KG, $kg)) {
                    throw new BusinessRuleViolation("Enter the dispatched kg of {$item->product->name}.");
                }
                if (bccomp($kg, (string) $item->quantity_kg, 3) > 0) {
                    throw new BusinessRuleViolation("More {$item->product->name} than approved cannot be dispatched ({$item->quantity_kg} kg approved).");
                }
                if (bccomp($kg, '0', 3) === 0) {
                    continue;
                }
                $this->stock->transfer($item->product, $movement->fromGodown, $transit, Weight::kg($kg), [
                    'source_type' => 'stock_movement_item', 'source_id' => $item->id, 'note' => $movement->number.' dispatched', 'lot_id' => $item->lot_id,
                ]);
                $item->forceFill(['dispatched_kg' => Weight::kg($kg)->kg])->save();
                $sent = $sent->plus(Weight::kg($kg));
            }
            if (bccomp($sent->kg, '0', 3) === 0) {
                throw new BusinessRuleViolation('Nothing to dispatch: enter the quantity loaded.');
            }
            $movement->forceFill(['status' => StockMovement::DISPATCHED, 'dispatched_by' => $this->actor->accountId(), 'dispatched_at' => now(),
                'remarks' => $note ? trim(($movement->remarks ? $movement->remarks."\n" : '').'Dispatch: '.trim($note)) : $movement->remarks])->save();
            $this->audit->record('stock_movement.dispatched', $movement, null, ['number' => $movement->number, 'kg' => $sent->kg]);

            return $movement->refresh();
        });
    }

    /**
     * Records what arrived ($rows item id => [received_kg, damaged_kg]). Good stock goes into the destination;
     * damaged stock stays in transit as an open discrepancy. May be done in several goes.
     *
     * @param  array<string, array{received_kg?: string|null, damaged_kg?: string|null}>  $rows
     */
    public function receive(StockMovement $movement, array $rows, ?string $note = null): StockMovement
    {
        $this->require('requisition.create');

        return DB::transaction(function () use ($movement, $rows, $note): StockMovement {
            $movement = $this->lock($movement, StockMovement::DISPATCHED, StockMovement::PARTIAL);
            $transit = $this->types->transitGodown();
            $any = false;
            foreach ($movement->items as $item) {
                $received = (string) ($rows[$item->id]['received_kg'] ?? '0') ?: '0';
                $damaged = (string) ($rows[$item->id]['damaged_kg'] ?? '0') ?: '0';
                if (! preg_match(self::KG, $received) || ! preg_match(self::KG, $damaged)) {
                    throw new BusinessRuleViolation("Enter the received and damaged kg of {$item->product->name}.");
                }
                if (bccomp($received, '0', 3) === 0 && bccomp($damaged, '0', 3) === 0) {
                    continue;
                }
                $total = bcadd($received, $damaged, 3);
                if (bccomp($total, $item->onTheRoadKg(), 3) > 0) {
                    throw new BusinessRuleViolation(sprintf('%s: %s kg is more than is still on the road (%s kg).', $item->product->name, $total, $item->onTheRoadKg()));
                }
                if (bccomp($received, '0', 3) > 0) {
                    $this->moveFromTransit($item, $transit, $movement->toGodown, Weight::kg($received), $movement->number.' received');
                }
                StockMovementReceipt::query()->create([
                    'stock_movement_id' => $movement->id, 'stock_movement_item_id' => $item->id,
                    'received_kg' => Weight::kg($received)->kg, 'damaged_kg' => Weight::kg($damaged)->kg, 'note' => self::text($note, 1000), 'created_at' => now(),
                ]);
                $item->forceFill([
                    'received_kg' => bcadd((string) $item->received_kg, $received, 3),
                    'damaged_kg' => bcadd((string) $item->damaged_kg, $damaged, 3),
                ]);
                if (bccomp($damaged, '0', 3) > 0) {
                    $item->discrepancy_status = StockMovementItem::DISCREPANCY_OPEN;
                }
                $item->save();
                $any = true;
            }
            if (! $any) {
                throw new BusinessRuleViolation('Enter the kg received (or damaged) for at least one item.');
            }
            $this->settleStatus($movement);
            $this->audit->record('stock_movement.received', $movement, null, ['number' => $movement->number, 'status' => $movement->status]);

            return $movement->refresh();
        });
    }

    /**
     * No more will arrive: what is still on the road is declared short. It stays in transit as an open
     * discrepancy for an approver to resolve.
     */
    public function closeReceiving(StockMovement $movement, string $note): StockMovement
    {
        $this->require('requisition.create');
        self::reason($note);

        return DB::transaction(function () use ($movement, $note): StockMovement {
            $movement = $this->lock($movement, StockMovement::DISPATCHED, StockMovement::PARTIAL);
            foreach ($movement->items as $item) {
                $left = $item->onTheRoadKg();
                if (bccomp($left, '0', 3) > 0) {
                    $item->forceFill(['shortage_kg' => bcadd((string) $item->shortage_kg, $left, 3), 'discrepancy_status' => StockMovementItem::DISCREPANCY_OPEN,
                        'discrepancy_note' => trim($note)])->save();
                }
            }
            $this->settleStatus($movement);
            $this->audit->record('stock_movement.receiving_closed', $movement, null, ['number' => $movement->number], ['reason' => trim($note)]);

            return $movement->refresh();
        });
    }

    /**
     * Resolves the damaged and short quantity of an item, which is held in transit:
     *   write_off — it is lost: taken out of stock (an adjustment);
     *   return    — it went back: into the source godown;
     *   accept    — it is usable after all: into the destination godown.
     * By an approver who did not receive it.
     */
    public function resolve(StockMovementItem $item, string $action, string $note): StockMovementItem
    {
        $this->require('requisition.approve');
        self::reason($note);
        if (! in_array($action, ['write_off', 'return', 'accept'], true)) {
            throw new BusinessRuleViolation('Choose write off, return to the source godown, or accept into the destination.');
        }

        return DB::transaction(function () use ($item, $action, $note): StockMovementItem {
            $item = StockMovementItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $movement = $this->lock($item->movement, StockMovement::PARTIAL, StockMovement::RECEIVED, StockMovement::DISPATCHED);
            if ($item->discrepancy_status !== StockMovementItem::DISCREPANCY_OPEN) {
                throw new BusinessRuleViolation('This item has no open discrepancy.');
            }
            $this->assertNotOwn($movement->received_by ?? $movement->dispatched_by, 'The person who received the stock cannot resolve its discrepancy.');
            $kg = Weight::kg(bcadd((string) $item->damaged_kg, (string) $item->shortage_kg, 3));
            $transit = $this->types->transitGodown();
            if (bccomp($kg->kg, '0', 3) > 0) {
                match ($action) {
                    'write_off' => $this->writeOffFromTransit($item, $transit, $kg, $movement->number.' discrepancy written off: '.trim($note)),
                    'return' => $this->moveFromTransit($item, $transit, $movement->fromGodown, $kg, $movement->number.' returned to source: '.trim($note)),
                    'accept' => $this->moveFromTransit($item, $transit, $movement->toGodown, $kg, $movement->number.' accepted at destination: '.trim($note)),
                };
            }
            $item->forceFill([
                'discrepancy_status' => ['write_off' => StockMovementItem::DISCREPANCY_WRITTEN_OFF, 'return' => StockMovementItem::DISCREPANCY_RETURNED,
                    'accept' => StockMovementItem::DISCREPANCY_ACCEPTED][$action],
                'discrepancy_note' => trim(($item->discrepancy_note ? $item->discrepancy_note."\n" : '').trim($note)),
                'resolved_by' => $this->actor->accountId(), 'resolved_at' => now(),
            ])->save();
            $this->audit->record('stock_movement.discrepancy_'.$action, $item, null, ['movement' => $movement->number, 'kg' => $kg->kg], ['reason' => trim($note)]);

            return $item;
        });
    }

    /** kg of the product held by approved, not yet dispatched movements from this godown. */
    public function reservedKg(string $productId, string $godownId, ?string $exceptMovementId = null): string
    {
        $kg = StockMovementItem::query()->where('product_id', $productId)
            ->whereHas('movement', fn ($q) => $q->where('from_godown_id', $godownId)->where('status', StockMovement::APPROVED)
                ->when($exceptMovementId, fn ($q) => $q->where('id', '<>', $exceptMovementId)))
            ->sum('quantity_kg');

        return bcadd((string) ($kg ?: '0'), '0', 3);
    }

    /** kg on the road towards this godown (dispatched, not yet received or resolved). */
    public function inTransitTo(string $productId, string $godownId): string
    {
        $total = '0';
        $items = StockMovementItem::query()->where('product_id', $productId)
            ->whereHas('movement', fn ($q) => $q->where('to_godown_id', $godownId)->whereIn('status', [StockMovement::DISPATCHED, StockMovement::PARTIAL]))->get();
        foreach ($items as $item) {
            $total = bcadd($total, $item->onTheRoadKg(), 3);
        }

        return $total;
    }

    /** Balance less what approved movements hold. */
    public function availableKg(Product $product, Godown $godown, ?string $exceptMovementId = null): string
    {
        return bcsub($this->stock->balance($product, $godown)->kg, $this->reservedKg($product->id, $godown->id, $exceptMovementId), 3);
    }

    // ------------------------------------------------------------------ internals

    /** @param  list<array{product_id: string, quantity_kg: string, lot_id?: string|null, note?: string|null}>  $items */
    private function writeItems(StockMovement $movement, Godown $from, Godown $to, array $items): void
    {
        if ($items === []) {
            throw new BusinessRuleViolation('Add at least one product to move.');
        }
        $seen = [];
        foreach ($items as $row) {
            $product = Product::query()->find($row['product_id'] ?? null) ?? throw new BusinessRuleViolation('Choose a product for every row.');
            if (! $product->is_stock_item) {
                throw new BusinessRuleViolation("{$product->name} is not a stock item.");
            }
            $kg = trim((string) ($row['quantity_kg'] ?? ''));
            if (! preg_match(self::KG, $kg) || bccomp($kg, '0', 3) <= 0) {
                throw new BusinessRuleViolation("Enter the kg of {$product->name} to move.");
            }
            if (! $to->accepts($product)) {
                throw new BusinessRuleViolation("{$to->name} does not take {$product->name}.");
            }
            $lotId = filled($row['lot_id'] ?? null) ? (string) $row['lot_id'] : null;
            if ($lotId !== null) {
                $lot = PaddyLot::query()->find($lotId);
                if ($lot === null || $lot->product_id !== $product->id) {
                    throw new BusinessRuleViolation("The lot chosen is not {$product->name}.");
                }
            }
            $key = $product->id.'|'.($lotId ?? '');
            if (isset($seen[$key])) {
                throw new BusinessRuleViolation("{$product->name} is on the movement twice; put it on one row.");
            }
            $seen[$key] = true;
            StockMovementItem::query()->create([
                'stock_movement_id' => $movement->id, 'product_id' => $product->id, 'lot_id' => $lotId,
                'quantity_kg' => Weight::kg($kg)->kg, 'note' => self::text($row['note'] ?? null, 500),
            ]);
        }
    }

    private function assertRoute(Godown $from, Godown $to): void
    {
        if ($from->id === $to->id) {
            throw new BusinessRuleViolation('Source and destination godown must be different.');
        }
        foreach ([$from, $to] as $g) {
            if ($g->status !== 'active') {
                throw new BusinessRuleViolation("{$g->name} is inactive.");
            }
            if ($g->is_system) {
                throw new BusinessRuleViolation('The "In transit" godown is used by the system; choose a real godown.');
            }
        }
    }

    private function assertAvailable(StockMovement $movement): void
    {
        $movement->loadMissing('items.product', 'fromGodown');
        $need = [];
        foreach ($movement->items as $item) {
            $need[$item->product_id] = bcadd($need[$item->product_id] ?? '0', (string) $item->quantity_kg, 3);
            if ($item->lot_id !== null) {
                $inLot = $this->stock->lotBalance($item->lot_id, $movement->from_godown_id);
                if (bccomp($inLot->kg, (string) $item->quantity_kg, 3) < 0) {
                    throw new BusinessRuleViolation(sprintf('Lot %s has %s kg in %s; %s kg asked.', $item->lot?->number, $inLot->kg, $movement->fromGodown->name, $item->quantity_kg));
                }
            }
        }
        foreach ($need as $productId => $kg) {
            $product = $movement->items->firstWhere('product_id', $productId)->product;
            $available = $this->availableKg($product, $movement->fromGodown, $movement->id);
            if (bccomp($available, $kg, 3) < 0) {
                throw new BusinessRuleViolation(sprintf('Not enough %s in %s: %s kg available (after approved movements), %s kg asked.',
                    $product->name, $movement->fromGodown->name, $available, $kg));
            }
        }
    }

    /**
     * Moves an item's stock out of transit, lot by lot as it went in (so another movement's paddy in transit
     * is never taken).
     */
    private function moveFromTransit(StockMovementItem $item, Godown $transit, Godown $to, Weight $kg, string $note): void
    {
        foreach ($this->transitPieces($item, $kg) as [$lotId, $piece]) {
            $this->stock->transfer($item->product, $transit, $to, $piece, [
                'source_type' => 'stock_movement_item', 'source_id' => $item->id, 'note' => $note, 'lot_id' => $lotId, 'no_lot' => $lotId === null,
            ]);
        }
    }

    private function writeOffFromTransit(StockMovementItem $item, Godown $transit, Weight $kg, string $note): void
    {
        foreach ($this->transitPieces($item, $kg) as [$lotId, $piece]) {
            $this->stock->post($item->product, $transit, Weight::zero()->minus($piece), StockEntry::ADJUSTMENT, [
                'source_type' => 'stock_movement_item', 'source_id' => $item->id, 'note' => $note, 'lot_id' => $lotId,
            ]);
        }
    }

    /** @return list<array{0: string|null, 1: Weight}> lot id and kg, taken from what this item still has in transit */
    private function transitPieces(StockMovementItem $item, Weight $kg): array
    {
        $held = StockEntry::query()->toBase()->where('source_type', 'stock_movement_item')->where('source_id', $item->id)
            ->where('godown_id', $this->types->transitGodown()->id)
            ->selectRaw('lot_id, SUM(quantity_kg) AS kg')->groupBy('lot_id')->orderBy('lot_id')->get();
        $pieces = [];
        $left = $kg;
        foreach ($held as $row) {
            if (bccomp($left->kg, '0', 3) <= 0) {
                break;
            }
            $have = bcadd((string) $row->kg, '0', 3);
            if (bccomp($have, '0', 3) <= 0) {
                continue;
            }
            $take = bccomp($have, $left->kg, 3) >= 0 ? $left : Weight::kg($have);
            $pieces[] = [$row->lot_id, $take];
            $left = $left->minus($take);
        }
        if (bccomp($left->kg, '0', 3) > 0) {
            throw new BusinessRuleViolation("Only part of this {$item->product->name} is still in transit.");
        }

        return $pieces;
    }

    private function settleStatus(StockMovement $movement): void
    {
        $movement->load('items');
        $onRoad = $movement->items->contains(fn (StockMovementItem $i) => bccomp($i->onTheRoadKg(), '0', 3) > 0);
        $movement->forceFill([
            'status' => $onRoad ? StockMovement::PARTIAL : StockMovement::RECEIVED,
            'received_by' => $this->actor->accountId(),
            'received_at' => $onRoad ? $movement->received_at : now(),
        ])->save();
    }

    private function lock(StockMovement $movement, string ...$allowed): StockMovement
    {
        /** @var StockMovement $fresh */
        $fresh = StockMovement::query()->whereKey($movement->getKey())->lockForUpdate()->firstOrFail();
        if (! in_array($fresh->status, $allowed, true)) {
            throw new BusinessRuleViolation("Stock movement {$fresh->number} is ".strtolower(StockMovement::STATUS_LABELS[$fresh->status] ?? $fresh->status).'.');
        }
        $fresh->load('items.product', 'items.lot', 'fromGodown', 'toGodown');

        return $fresh;
    }

    /** Maker-checker by person, not by login. */
    private function assertNotOwn(?string $makerAccountId, string $message): void
    {
        $makerPerson = $makerAccountId ? LoginAccount::query()->whereKey($makerAccountId)->value('person_id') : null;
        if ($makerPerson !== null && $makerPerson === $this->actor->personId() && ! SelfApproval::allowed($this->actor->account())) {
            throw new BusinessRuleViolation($message);
        }
    }

    private function require(string $permission): void
    {
        if (! $this->can($permission)) {
            throw new BusinessRuleViolation("You need '{$permission}' for this.");
        }
    }

    private function can(string $permission): bool
    {
        return $this->actor->account()?->hasPermission($permission) ?? false;
    }

    private static function reason(string $note): void
    {
        if (mb_strlen(trim($note)) < 5) {
            throw new BusinessRuleViolation('Give a reason (at least 5 characters).');
        }
    }

    private static function text(?string $text, int $max): ?string
    {
        return filled($text) ? mb_substr(trim((string) $text), 0, $max) : null;
    }
}
