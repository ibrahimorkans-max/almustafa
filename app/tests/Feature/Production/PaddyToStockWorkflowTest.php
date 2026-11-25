<?php

declare(strict_types=1);

use App\Domain\Inventory\GodownTypes;
use App\Domain\Inventory\PaddyLots;
use App\Domain\Inventory\PaddyStockEntries;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockMovements;
use App\Domain\Production\BatchCosting;
use App\Domain\Production\BatchWorkflow;
use App\Domain\Production\Recovery;
use App\Domain\Shared\BusinessRuleViolation;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionBatchLine;
use App\Support\Values\Weight;
use Tests\Support\InventoryFixtures;
use Tests\Support\Make;

/*
 * The journey of paddy from receiving to finished stock (docs/production-godowns.md), with the
 * scenarios of the brief: receiving into a lot, transfer to the production floor, a posted batch,
 * duplicate posting, too little stock, a short transfer and a reversal.
 */

beforeEach(function () {
    $this->f = new InventoryFixtures(Make::entity('PDY'));
    $this->f->as($this->f->gate->owner);
    $godown = fn (string $code, string $name, string $type) => Godown::query()->create(['code' => $code, 'name' => $name, 'type' => $type]);
    $this->paddyA = $godown('PA', 'Paddy Godown A', 'paddy');
    $this->floor = $godown('PF', 'Production Floor', GodownTypes::PRODUCTION_FLOOR);
    $this->riceG = $godown('RG', 'Rice Godown', 'finished_rice');
    $this->sgG = $godown('SG', 'Short Green Godown', 'short_green');
    $this->brokenG = $godown('BG', 'Broken Rice Godown', 'by_product');
    $this->branG = $godown('BR', 'Bran Godown', 'by_product');
    $this->huskG = $godown('HG', 'Husk Godown', 'by_product');
    $this->wasteG = $godown('WG', 'Waste Godown', 'waste');
    $this->shortGreen = Product::query()->create(['code' => 'SGR', 'name' => 'Short Green', 'category' => 'by_product', 'sale_unit' => 'kg', 'default_godown_id' => $this->sgG->id]);
    $this->dust = Product::query()->create(['code' => 'DUST', 'name' => 'Dust', 'category' => 'waste', 'sale_unit' => 'kg', 'default_godown_id' => $this->wasteG->id]);
    $this->stock = app(StockLedger::class);
    $this->moves = app(StockMovements::class);
    $this->flow = app(BatchWorkflow::class);
});

function kgIn(object $t, Product $p, Godown $g): string
{
    return $t->stock->balance($p, $g)->kg;
}

function receivePaddy(object $t, string $kg): PaddyLot
{
    $t->f->as($t->f->storeManager);
    $entry = app(PaddyStockEntries::class)->record([
        'product_id' => $t->f->paddy->id, 'godown_id' => $t->paddyA->id, 'gross_kg' => $kg, 'tare_kg' => '0', 'remarks' => 'Test receiving',
    ], post: true);

    return PaddyLot::query()->where('paddy_stock_entry_id', $entry->id)->firstOrFail();
}

/** Paddy A → production floor, approved by a second person, dispatched and received. */
function moveToFloor(object $t, string $kg, ?string $receivedKg = null): StockMovement
{
    $t->f->as($t->f->storeManager);
    $m = $t->moves->create($t->paddyA, $t->floor, [['product_id' => $t->f->paddy->id, 'quantity_kg' => $kg]], reason: 'For milling', submit: true);
    $t->f->as($t->f->supervisor);
    $t->moves->approve($m);
    $t->f->as($t->f->storeManager);
    $t->moves->dispatch($m);
    $item = $m->items()->first();

    return $t->moves->receive($m, [$item->id => ['received_kg' => $receivedKg ?? $kg]]);
}

/** The brief's batch: 10 000 kg paddy → rice 6 200, short green 500, broken 800, bran 1 000, husk 1 200, dust 200; 100 kg lost. */
function briefBatch(object $t): ProductionBatch
{
    $t->f->as($t->f->supervisor);
    $b = $t->flow->plan(['paddy_product_id' => $t->f->paddy->id, 'source_godown_id' => $t->paddyA->id, 'floor_godown_id' => $t->floor->id,
        'planned_kg' => '10000', 'shift' => 'Day', 'machine' => 'Line 1'], submit: true);
    $t->f->as($t->f->supervisor2);
    $t->flow->approve($b);
    $t->f->as($t->f->supervisor);
    $t->flow->start($b);
    $t->flow->setLines($b, ProductionBatchLine::INPUT, [['product_id' => $t->f->paddy->id, 'godown_id' => $t->floor->id, 'quantity_kg' => '10000']]);
    $t->flow->setLines($b, ProductionBatchLine::OUTPUT, [
        ['product_id' => $t->f->rice->id, 'godown_id' => $t->riceG->id, 'quantity_kg' => '6200'],
        ['product_id' => $t->shortGreen->id, 'quantity_kg' => '500'],
        ['product_id' => $t->f->broken->id, 'godown_id' => $t->brokenG->id, 'quantity_kg' => '800'],
        ['product_id' => $t->f->bran->id, 'godown_id' => $t->branG->id, 'quantity_kg' => '1000'],
        ['product_id' => $t->f->husk->id, 'godown_id' => $t->huskG->id, 'quantity_kg' => '1200'],
        ['product_id' => $t->dust->id, 'quantity_kg' => '200'],
    ]);

    return $t->flow->complete($b);
}

it('scenario 1: receives paddy into a godown as a numbered lot', function () {
    $lot = receivePaddy($this, '10000');

    expect(kgIn($this, $this->f->paddy, $this->paddyA))->toBe('10000.000')
        ->and($lot->number)->toContain('/PL/')
        ->and($lot->received_kg)->toBe('10000.000')
        ->and($this->stock->lotBalance($lot->id, $this->paddyA->id)->kg)->toBe('10000.000')
        ->and(StockEntry::query()->where('lot_id', $lot->id)->where('movement', StockEntry::RECEIPT)->count())->toBe(1);
});

it('scenario 2: transfers paddy to the production floor through transit, with approval', function () {
    $lot = receivePaddy($this, '10000');
    $m = moveToFloor($this, '10000');

    expect($m->status)->toBe(StockMovement::RECEIVED)
        ->and(kgIn($this, $this->f->paddy, $this->paddyA))->toBe('0.000')
        ->and(kgIn($this, $this->f->paddy, $this->floor))->toBe('10000.000')
        ->and(kgIn($this, $this->f->paddy, app(GodownTypes::class)->transitGodown()))->toBe('0.000')
        // The lot travelled with the paddy.
        ->and($this->stock->lotBalance($lot->id, $this->floor->id)->kg)->toBe('10000.000')
        ->and($this->stock->verify())->toBe([]);
});

it('refuses a transfer to the same godown, of more than is available, and the maker approving it', function () {
    receivePaddy($this, '1000');
    $this->f->as($this->f->storeManager);

    expect(fn () => $this->moves->create($this->paddyA, $this->paddyA, [['product_id' => $this->f->paddy->id, 'quantity_kg' => '10']]))
        ->toThrow(BusinessRuleViolation::class, 'must be different');
    expect(fn () => $this->moves->create($this->paddyA, $this->floor, [['product_id' => $this->f->paddy->id, 'quantity_kg' => '1500']], submit: true))
        ->toThrow(BusinessRuleViolation::class, 'Not enough');

    $this->f->as($this->f->supervisor);
    $m = $this->moves->create($this->paddyA, $this->floor, [['product_id' => $this->f->paddy->id, 'quantity_kg' => '800']], submit: true);
    expect(fn () => $this->moves->approve($m))->toThrow(BusinessRuleViolation::class, 'own');

    // Approved stock is reserved: a second movement cannot take it too.
    $this->f->as($this->f->supervisor2);
    $this->moves->approve($m);
    $this->f->as($this->f->storeManager);
    expect(fn () => $this->moves->create($this->paddyA, $this->floor, [['product_id' => $this->f->paddy->id, 'quantity_kg' => '300']], submit: true))
        ->toThrow(BusinessRuleViolation::class, 'after approved movements')
        ->and(kgIn($this, $this->f->paddy, $this->paddyA))->toBe('1000.000');
});

it('scenario 3: posts the batch — paddy out of the floor, every output into its godown, process loss without stock', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '10000');
    $b = briefBatch($this);

    // Nothing moved before posting.
    expect(kgIn($this, $this->f->paddy, $this->floor))->toBe('10000.000')
        ->and(kgIn($this, $this->f->rice, $this->riceG))->toBe('0.000');

    $this->f->as($this->f->supervisor2);
    $b = $this->flow->post($b);

    expect($b->status)->toBe(ProductionBatch::POSTED)
        ->and(kgIn($this, $this->f->paddy, $this->floor))->toBe('0.000')
        ->and(kgIn($this, $this->f->rice, $this->riceG))->toBe('6200.000')
        ->and(kgIn($this, $this->shortGreen, $this->sgG))->toBe('500.000')
        ->and(kgIn($this, $this->f->broken, $this->brokenG))->toBe('800.000')
        ->and(kgIn($this, $this->f->bran, $this->branG))->toBe('1000.000')
        ->and(kgIn($this, $this->f->husk, $this->huskG))->toBe('1200.000')
        ->and(kgIn($this, $this->dust, $this->wasteG))->toBe('200.000')
        ->and($this->stock->verify())->toBe([]);

    $r = $this->flow->summary($b)['recovery'];
    expect($r['input_kg'])->toBe('10000.000')
        ->and($r['output_kg'])->toBe('9900.000')
        ->and($r['process_loss_kg'])->toBe('100.000')
        ->and(bcadd($r['accounted_kg'], $r['process_loss_kg'], 3))->toBe('10000.000')
        ->and($r['rice_pct'])->toBe('62.00')
        ->and($r['waste_pct'])->toBe('2.00')
        ->and($r['process_loss_pct'])->toBe('1.00');

    // Every kg of the batch's paddy is traced to the lot it came from.
    $lots = app(PaddyLots::class)->ofBatch($b);
    expect($lots)->toHaveCount(1)->and($lots[0]['kg'])->toBe('10000.000');
});

it('scenario 4: refuses to post the same batch twice without changing stock', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '10000');
    $b = briefBatch($this);
    $this->f->as($this->f->supervisor2);
    $this->flow->post($b);
    $rows = StockEntry::query()->count();

    expect(fn () => $this->flow->post($b))->toThrow(BusinessRuleViolation::class, 'posted')
        ->and(StockEntry::query()->count())->toBe($rows)
        ->and(kgIn($this, $this->f->rice, $this->riceG))->toBe('6200.000');
});

it('scenario 5: refuses to consume more paddy than the floor holds, and posts nothing', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '9000');
    $b = briefBatch($this);   // consumes 10 000 from the floor, which has 9 000
    $this->f->as($this->f->supervisor2);
    $rows = StockEntry::query()->count();

    expect(fn () => $this->flow->post($b))->toThrow(BusinessRuleViolation::class, 'Not enough')
        ->and($b->fresh()->status)->toBe(ProductionBatch::COMPLETED)
        ->and(StockEntry::query()->count())->toBe($rows)
        ->and(kgIn($this, $this->f->rice, $this->riceG))->toBe('0.000');
});

it('scenario 6: a short transfer leaves the missing kg in transit as an open discrepancy until an approver resolves it', function () {
    receivePaddy($this, '10000');
    $m = moveToFloor($this, '10000', '9900');
    $transit = app(GodownTypes::class)->transitGodown();

    expect($m->status)->toBe(StockMovement::PARTIAL)
        ->and(kgIn($this, $this->f->paddy, $this->floor))->toBe('9900.000')
        ->and(kgIn($this, $this->f->paddy, $transit))->toBe('100.000');

    $this->f->as($this->f->storeManager);
    $m = $this->moves->closeReceiving($m, 'Bags short on arrival');
    $item = $m->items()->first();
    expect($m->status)->toBe(StockMovement::RECEIVED)
        ->and($item->shortage_kg)->toBe('100.000')
        ->and($item->discrepancy_status)->toBe(StockMovementItem::DISCREPANCY_OPEN)
        ->and(kgIn($this, $this->f->paddy, $transit))->toBe('100.000');   // not silently removed

    // The receiver cannot resolve it; another approver writes it off with a reason.
    $this->f->as($this->f->supervisor);
    $this->moves->resolve($item, 'write_off', 'Confirmed lost on the road, driver informed');
    expect($item->fresh()->discrepancy_status)->toBe(StockMovementItem::DISCREPANCY_WRITTEN_OFF)
        ->and(kgIn($this, $this->f->paddy, $transit))->toBe('0.000')
        ->and(StockEntry::query()->where('movement', StockEntry::ADJUSTMENT)->sum('quantity_kg'))->toEqual(-100)
        ->and($this->stock->verify())->toBe([]);
});

it('scenario 7: reverses a posted batch with opposite entries, approved by a second person, keeping the originals', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '10000');
    $b = briefBatch($this);
    $this->f->as($this->f->supervisor2);
    $b = $this->flow->post($b);
    $rows = StockEntry::query()->count();

    $this->f->as($this->f->supervisor);
    $this->flow->requestReversal($b, 'Wrong paddy variety entered');
    expect(fn () => $this->flow->approveReversal($b))->toThrow(BusinessRuleViolation::class, 'asked for');

    $this->f->as($this->f->supervisor2);
    $b = $this->flow->approveReversal($b);

    expect($b->status)->toBe(ProductionBatch::REVERSED)
        ->and(kgIn($this, $this->f->paddy, $this->floor))->toBe('10000.000')
        ->and(kgIn($this, $this->f->rice, $this->riceG))->toBe('0.000')
        ->and(kgIn($this, $this->dust, $this->wasteG))->toBe('0.000')
        ->and(StockEntry::query()->count())->toBeGreaterThan($rows)            // originals kept, opposites added
        ->and(StockEntry::query()->where('movement', StockEntry::REVERSAL)->count())->toBe(7)
        ->and($this->stock->verify())->toBe([]);
});

it('stops a reversal when an output is no longer in its godown, and changes nothing', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '10000');
    $b = briefBatch($this);
    $this->f->as($this->f->supervisor2);
    $b = $this->flow->post($b);
    // Some rice has gone (sold, moved …).
    $this->f->as($this->f->gate->owner);
    $this->stock->post($this->f->rice, $this->riceG, Weight::kg('-100'), StockEntry::DISPATCH, ['note' => 'sold']);

    $this->f->as($this->f->supervisor);
    $this->flow->requestReversal($b, 'Weights were wrong');
    $this->f->as($this->f->supervisor2);
    expect(fn () => $this->flow->approveReversal($b))->toThrow(BusinessRuleViolation::class, 'cannot be reversed')
        ->and($b->fresh()->status)->toBe(ProductionBatch::POSTED)
        ->and(kgIn($this, $this->f->rice, $this->riceG))->toBe('6100.000');
});

it('needs a reason to post a process loss above the limit, and refuses more out than in', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '10000');
    $b = briefBatch($this);
    $this->f->as($this->f->supervisor);
    $this->flow->reopen($b);
    $this->flow->setLines($b, ProductionBatchLine::OUTPUT, [['product_id' => $this->f->rice->id, 'godown_id' => $this->riceG->id, 'quantity_kg' => '6000']]);
    $this->flow->complete($b);

    $this->f->as($this->f->supervisor2);
    expect(fn () => $this->flow->post($b))->toThrow(BusinessRuleViolation::class, 'above the limit');
    $b = $this->flow->post($b, 'Drying loss not weighed separately this time');
    expect($b->status)->toBe(ProductionBatch::POSTED)->and($b->loss_note)->toContain('Drying');

    $this->f->as($this->f->supervisor);
    $c = $this->flow->plan(['paddy_product_id' => $this->f->paddy->id, 'source_godown_id' => $this->paddyA->id, 'planned_kg' => '100'], submit: true);
    $this->f->as($this->f->supervisor2);
    $this->flow->approve($c);
    $this->flow->start($c);
    $this->flow->setLines($c, ProductionBatchLine::INPUT, [['product_id' => $this->f->paddy->id, 'godown_id' => $this->floor->id, 'quantity_kg' => '100']]);
    $this->flow->setLines($c, ProductionBatchLine::OUTPUT, [['product_id' => $this->f->rice->id, 'godown_id' => $this->riceG->id, 'quantity_kg' => '150']]);
    $this->flow->complete($c);
    expect(fn () => $this->flow->post($c, 'whatever reason'))->toThrow(BusinessRuleViolation::class, 'More was weighed out');
});

it('keeps moisture loss apart from waste and process loss', function () {
    $r = Recovery::of('10000', ['r' => '6200', 'b' => '2000', 'w' => '200'], ['r' => 'rice', 'b' => 'by_product', 'w' => 'waste'], '300');

    expect($r['moisture_kg'])->toBe('300.000')->and($r['moisture_pct'])->toBe('3.00')
        ->and($r['waste_kg'])->toBe('200.000')
        ->and($r['process_loss_kg'])->toBe('1300.000')
        ->and($r['accounted_kg'])->toBe('8700.000')
        ->and($r['total_recovery_pct'])->toBe('82.00');
});

it('lets only an approver send an output away from its default godown, and checks what a godown takes', function () {
    receivePaddy($this, '1000');
    $this->f->as($this->f->supervisor);
    $b = $this->flow->plan(['paddy_product_id' => $this->f->paddy->id, 'source_godown_id' => $this->paddyA->id, 'planned_kg' => '1000']);
    $op = Make::account($this->f->entity, 'PRODUCTION_OPERATOR');
    $this->f->as($op);
    expect(fn () => $this->flow->setLines($b, ProductionBatchLine::OUTPUT, [['product_id' => $this->shortGreen->id, 'godown_id' => $this->riceG->id, 'quantity_kg' => '5']]))
        ->toThrow(BusinessRuleViolation::class, 'default godown');

    $this->riceG->forceFill(['allowed_categories' => ['rice']])->save();
    $this->f->as($this->f->supervisor);
    expect(fn () => $this->flow->setLines($b, ProductionBatchLine::OUTPUT, [['product_id' => $this->f->bran->id, 'godown_id' => $this->riceG->id, 'quantity_kg' => '5']]))
        ->toThrow(BusinessRuleViolation::class, 'does not take');
});

it('costs a batch: paddy at its average plus labour, by-products at their value, the rest over the rice', function () {
    receivePaddy($this, '10000');
    moveToFloor($this, '10000');
    $b = briefBatch($this);
    $this->f->as($this->f->supervisor);
    $this->flow->setCosts($b, [['kind' => 'labour', 'amount_paise' => 5_000_000], ['kind' => 'electricity', 'amount_paise' => 2_000_000]]);
    $c = app(BatchCosting::class)->of($b->fresh());

    expect($c['other_paise'])->toBe(7_000_000)
        ->and($c['total_paise'])->toBe($c['paddy_paise'] + 7_000_000)
        ->and(collect($c['rows'])->firstWhere('product', 'Rice 1121 (head)')['kg'])->toBe('6200.000');
});

it('takes paddy from the oldest lot first and keeps lots equal to the godown balance', function () {
    $first = receivePaddy($this, '600');
    $this->travel(1)->minutes();
    $second = receivePaddy($this, '600');
    $this->f->as($this->f->gate->owner);
    // Paddy leaving without a named lot (as an old sale slip does) comes out of the oldest lot.
    $this->stock->post($this->f->paddy, $this->paddyA, Weight::kg('-100'), StockEntry::DISPATCH, ['note' => 'old-style sale']);
    expect($this->stock->lotBalance($first->id, $this->paddyA->id)->kg)->toBe('500.000');

    $this->stock->transfer($this->f->paddy, $this->paddyA, $this->floor, Weight::kg('700'));
    expect($this->stock->lotBalance($first->id, $this->floor->id)->kg)->toBe('500.000')
        ->and($this->stock->lotBalance($second->id, $this->floor->id)->kg)->toBe('200.000')
        ->and($this->stock->lotBalance($second->id, $this->paddyA->id)->kg)->toBe('400.000')
        ->and($this->stock->verify())->toBe([]);
});
