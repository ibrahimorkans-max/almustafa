<?php

declare(strict_types=1);

use App\Domain\Documents\RecordDocuments;
use App\Domain\Inventory\GodownTypes;
use App\Domain\Inventory\PaddyStockEntries;
use App\Domain\Inventory\StockLedger;
use App\Domain\Reports\ProductionReports;
use App\Domain\Reports\ReportCatalog;
use App\Filament\Pages\GodownStockPage;
use App\Filament\Pages\ProductionDashboardPage;
use App\Filament\Resources\Inventory\PaddyLotResource\Pages\ListPaddyLots;
use App\Filament\Resources\Inventory\PaddyLotResource\Pages\ViewPaddyLot;
use App\Filament\Resources\Inventory\StockMovementResource\Pages\CreateStockMovement;
use App\Filament\Resources\Inventory\StockMovementResource\Pages\ListStockMovements;
use App\Filament\Resources\Inventory\StockMovementResource\Pages\ViewStockMovement;
use App\Filament\Resources\Masters\GodownTypeResource\Pages\ManageGodownTypes;
use App\Filament\Resources\Production\ProductionBatchResource\Pages\PlanProductionBatch;
use App\Filament\Resources\Production\ProductionBatchResource\Pages\ViewProductionBatch;
use App\Filament\Widgets\Production\ProductionKpis;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockMovement;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\GodownType;
use App\Models\Production\ProductionBatch;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\InventoryFixtures;
use Tests\Support\Make;

/* The screens, reports and API of production, godowns and stock movement. */

beforeEach(function () {
    $this->f = new InventoryFixtures(Make::entity('PSC'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->f->as($this->f->gate->owner);
    $this->floor = Godown::query()->create(['code' => 'PF', 'name' => 'Production Floor', 'type' => GodownTypes::PRODUCTION_FLOOR]);
    $this->riceG = Godown::query()->create(['code' => 'RG', 'name' => 'Rice Godown', 'type' => 'finished_rice']);
    $this->f->as($this->f->storeManager);
    app(PaddyStockEntries::class)->record(['product_id' => $this->f->paddy->id, 'godown_id' => $this->f->silo->id, 'gross_kg' => '5000', 'tare_kg' => '0'], post: true);
});

function asUser(object $t, LoginAccount $account): void
{
    app('auth')->forgetGuards();
    $t->flushSession();
    $t->actingAs($account, 'web')->withSession(Make::webSession($account));
    $t->f->as($account);
}

it('shows godown types, godown stock with lots, and paddy lots with their trace', function () {
    asUser($this, $this->f->supervisor);
    Livewire::test(ManageGodownTypes::class)->assertOk()->assertSee('Production floor')->assertSee('Finished rice godown');
    expect(GodownType::query()->where('code', 'transit')->exists())->toBeTrue();

    $lot = PaddyLot::query()->sole();
    Livewire::test(GodownStockPage::class, ['godown' => $this->f->silo->id])->assertOk()
        ->assertSee($this->f->paddy->name)->assertSee($lot->number)->assertSee('Available (kg)');
    Livewire::test(ListPaddyLots::class)->assertOk()->assertSee($lot->number);
    Livewire::test(ViewPaddyLot::class, ['record' => $lot->id])->assertOk()->assertSee('Where it is now')->assertSee('Paddy silo 1');
});

it('runs a stock transfer from the screens: create, approve, dispatch, receive short, resolve', function () {
    asUser($this, $this->f->storeManager);
    Livewire::test(CreateStockMovement::class)
        ->fillForm(['from_godown_id' => $this->f->silo->id, 'to_godown_id' => $this->floor->id, 'movement_date' => now()->toDateString(), 'reason' => 'For milling',
            'items' => [['product_id' => $this->f->paddy->id, 'quantity_kg' => '3000']]])
        ->call('create')->assertHasNoFormErrors();
    $m = StockMovement::query()->sole();
    expect($m->status)->toBe(StockMovement::PENDING);
    Livewire::test(ListStockMovements::class)->assertOk()->assertSee($m->number)->assertSee('Pending approval');

    Livewire::test(ViewStockMovement::class, ['record' => $m->id])->callAction('approve')->assertNotified('You cannot approve your own stock movement.');
    asUser($this, $this->f->supervisor);
    Livewire::test(ViewStockMovement::class, ['record' => $m->id])->callAction('approve', ['note' => 'ok'])->assertNotified('Approved');
    asUser($this, $this->f->storeManager);
    $item = $m->items()->first();
    Livewire::test(ViewStockMovement::class, ['record' => $m->id])->callAction('dispatch', ['items' => [$item->id => ['kg' => '3000']]])->assertNotified('Dispatched');
    Livewire::test(ViewStockMovement::class, ['record' => $m->id])->callAction('receive', ['items' => [$item->id => ['received_kg' => '2950', 'damaged_kg' => '20']]])->assertNotified('Received');
    Livewire::test(ViewStockMovement::class, ['record' => $m->id])->callAction('close', ['note' => 'Two bags missing'])->assertNotified('Receiving closed');
    asUser($this, $this->f->supervisor);
    Livewire::test(ViewStockMovement::class, ['record' => $m->id])
        ->callAction('resolve', ['item_id' => $item->id, 'action' => 'return', 'note' => 'Bags found at the silo'])->assertNotified('Discrepancy resolved');

    $ledger = app(StockLedger::class);
    expect($ledger->balance($this->f->paddy, $this->floor)->kg)->toBe('2950.000')
        ->and($ledger->balance($this->f->paddy, $this->f->silo)->kg)->toBe('2050.000')
        ->and($ledger->verify())->toBe([])
        ->and(app(RecordDocuments::class)->pdf('stock_movement', $m->fresh()))->toStartWith('%PDF');
});

it('plans, approves, enters, completes and posts a batch from the screens', function () {
    asUser($this, $this->f->supervisor);
    Livewire::test(PlanProductionBatch::class)
        ->fillForm(['opened_at' => now()->subHour()->format('Y-m-d H:i'), 'shift' => 'Day', 'paddy_product_id' => $this->f->paddy->id,
            'source_godown_id' => $this->f->silo->id, 'planned_kg' => '1000', 'machine' => 'Line 1'])
        ->call('create')->assertHasNoFormErrors();
    $b = ProductionBatch::query()->where('workflow', ProductionBatch::STAGED)->sole();
    expect($b->status)->toBe(ProductionBatch::PENDING);

    asUser($this, $this->f->supervisor2);
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->callAction('s_approve', ['note' => 'go'])->assertHasNoActionErrors()->assertNotified('Batch approved');
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->callAction('s_start')->assertHasNoActionErrors()->assertNotified('Production started');
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])
        ->mountAction('s_input')->set('mountedActionsData.0.rows', [['godown_id' => $this->f->silo->id, 'quantity_kg' => '1000', 'product_id' => $this->f->paddy->id]])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Paddy saved');
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])
        ->mountAction('s_output')->set('mountedActionsData.0.rows', [
            ['product_id' => $this->f->rice->id, 'godown_id' => $this->riceG->id, 'quantity_kg' => '640'],
            ['product_id' => $this->f->husk->id, 'godown_id' => $this->f->store->id, 'quantity_kg' => '200'],
            ['product_id' => $this->f->bran->id, 'godown_id' => $this->f->store->id, 'quantity_kg' => '140'],
        ])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Outputs saved');
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->callAction('s_moisture', ['kg' => '10'])->assertHasNoActionErrors()->assertNotified('Moisture loss saved');
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->callAction('s_complete')->assertHasNoActionErrors()->assertNotified('Batch completed');
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->assertSee('Weight account')->assertSee('10.000 kg (1.00 %)');

    asUser($this, $this->f->supervisor);
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->callAction('s_post')->assertHasNoActionErrors()->assertNotified('You cannot post your own production batch; another approver must.');
    asUser($this, $this->f->supervisor2);
    Livewire::test(ViewProductionBatch::class, ['record' => $b->id])->callAction('s_post')->assertHasNoActionErrors()->assertNotified('Batch posted to stock');

    expect($b->fresh()->status)->toBe(ProductionBatch::POSTED)
        ->and(app(StockLedger::class)->balance($this->f->rice, $this->riceG)->kg)->toBe('640.000')
        ->and(app(RecordDocuments::class)->pdf('batch', $b->fresh()))->toStartWith('%PDF');
});

it('shows the production dashboard from real figures', function () {
    asUser($this, $this->f->supervisor);
    $this->get(ProductionDashboardPage::getUrl())->assertOk()->assertSee('Production dashboard');
    Livewire::test(ProductionKpis::class, ['filters' => ['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]])
        ->assertOk()->assertSee('Paddy received')->assertSee('5,000 kg');

    $gate = Make::account($this->f->entity, 'GATE_OPERATOR', ['mfa' => true]);
    asUser($this, $gate);
    $this->get(ProductionDashboardPage::getUrl())->assertForbidden();
});

it('builds every production report, on screen, as PDF and as Excel', function () {
    $this->f->as($this->f->supervisor);
    $from = CarbonImmutable::now('Asia/Karachi')->subDays(7);
    $to = CarbonImmutable::now('Asia/Karachi');
    $catalog = app(ReportCatalog::class);
    foreach (array_keys(ProductionReports::KEYS) as $key) {
        expect(ReportCatalog::REPORTS)->toHaveKey($key);
        $parts = $catalog->build($key, $from, $to);
        expect($parts)->not->toBeEmpty()->and($parts[0]['lines'] ?? [])->not->toContain('Unknown report '.$key.'.');
    }
    expect($catalog->pdf(['lot_traceability', 'godown_stock'], $from, $to))->toStartWith('%PDF')
        ->and(strlen($catalog->excel(['daily_production', 'stock_ledger'], $from, $to)))->toBeGreaterThan(1000);
    $lot = PaddyLot::query()->sole();
    expect(collect($catalog->build('lot_traceability', $from, $to)[0]['rows'])->flatten()->all())->toContain($lot->number);
});

it('runs the same journey over the API, with the same rules', function () {
    $headers = fn (LoginAccount $a) => Make::apiHeaders(Make::apiTokens($a));
    $store = $headers($this->f->storeManager);
    $boss = $headers($this->f->supervisor);
    $boss2 = $headers($this->f->supervisor2);

    $this->getJson('/api/v1/godowns', $store)->assertOk()->assertJsonFragment(['code' => 'PF']);
    $this->getJson("/api/v1/godowns/{$this->f->silo->id}/stock", $store)->assertOk()->assertJsonPath('data.0.on_hand_kg', '5000.000');

    $m = $this->postJson('/api/v1/stock-movements', ['from_godown_id' => $this->f->silo->id, 'to_godown_id' => $this->floor->id, 'submit' => true,
        'items' => [['product_id' => $this->f->paddy->id, 'quantity_kg' => '5000']]], $store)->assertCreated()->json('data');
    $this->postJson("/api/v1/stock-movements/{$m['id']}/approve", [], $store)->assertStatus(422);
    $this->postJson("/api/v1/stock-movements/{$m['id']}/approve", [], $boss)->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson("/api/v1/stock-movements/{$m['id']}/dispatch", [], $store)->assertOk()->assertJsonPath('data.status', 'dispatched');
    $this->postJson("/api/v1/stock-movements/{$m['id']}/receive", ['items' => [$m['items'][0]['id'] => ['received_kg' => '5000']]], $store)
        ->assertOk()->assertJsonPath('data.status', 'received');

    $b = $this->postJson('/api/v1/production/batches', ['paddy_product_id' => $this->f->paddy->id, 'source_godown_id' => $this->f->silo->id,
        'floor_godown_id' => $this->floor->id, 'planned_kg' => '5000', 'submit' => true], $boss)->assertCreated()->json('data');
    $this->postJson("/api/v1/production/batches/{$b['id']}/approve", [], $boss2)->assertOk();
    $this->postJson("/api/v1/production/batches/{$b['id']}/start", [], $boss2)->assertOk();
    $this->postJson("/api/v1/production/batches/{$b['id']}/inputs", ['rows' => [['godown_id' => $this->floor->id, 'quantity_kg' => '5000']]], $boss2)->assertOk();
    $this->postJson("/api/v1/production/batches/{$b['id']}/outputs", ['rows' => [
        ['product_id' => $this->f->rice->id, 'godown_id' => $this->riceG->id, 'quantity_kg' => '3250'],
        ['product_id' => $this->f->husk->id, 'godown_id' => $this->f->store->id, 'quantity_kg' => '1700'],
    ]], $boss2)->assertOk()->assertJsonPath('data.recovery.rice_pct', '65.00');
    $this->postJson("/api/v1/production/batches/{$b['id']}/complete", [], $boss2)->assertOk();
    $this->postJson("/api/v1/production/batches/{$b['id']}/post", [], $boss2)->assertOk()->assertJsonPath('data.status', 'posted');
    $this->postJson("/api/v1/production/batches/{$b['id']}/post", [], $boss)->assertStatus(422);

    $this->getJson('/api/v1/production/reports/summary', $boss)->assertOk()->assertJsonPath('kpis.rice_kg', '3250.000');
    $this->getJson('/api/v1/production/reports/recovery', $boss)->assertOk()->assertJsonPath('data.0.rice_pct', '65.00');
    $this->getJson('/api/v1/inventory/ledger?batch_id='.$b['id'], $boss)->assertOk()->assertJsonPath('meta.total', 3);

    // No production.view: no production API.
    $gate = $headers(Make::account($this->f->entity, 'GATE_OPERATOR'));
    $this->getJson('/api/v1/production/batches', $gate)->assertForbidden();
});
