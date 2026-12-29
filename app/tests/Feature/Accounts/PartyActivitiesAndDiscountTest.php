<?php

declare(strict_types=1);

use App\Domain\Accounts\Books;
use App\Domain\Accounts\ChartOfAccounts;
use App\Domain\Accounts\PaperRecords;
use App\Domain\Accounts\PartyStatementReport;
use App\Domain\Accounts\PurchaseBillService;
use App\Domain\Gate\GatePasses;
use App\Domain\Masters\PartyActivities;
use App\Domain\Reports\Balances;
use App\Domain\Sales\QuickBills;
use App\Domain\Sales\SalesBillService;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Pages\PartyActivitiesPage;
use App\Filament\Pages\PartyStatementPage;
use App\Filament\Pages\PartyTransactionsPage;
use App\Filament\Pages\ProductionDashboardPage;
use App\Filament\Pages\StockReportPage;
use App\Filament\Resources\Accounts\PurchaseBillResource\Pages\ViewPurchaseBill;
use App\Models\Accounts\VoucherLine;
use App\Models\Masters\Party;
use App\Models\Masters\Product;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\Make;
use Tests\Support\SalesFixtures;

beforeEach(function () {
    $this->f = new SalesFixtures(Make::entity('PAD'));
    $this->owner = $this->f->acc->owner;
    $this->seller = $this->f->inv->gate->seller;
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->owner, 'web')->withSession(Make::webSession($this->owner));
    $this->f->as($this->owner);
});

function padBalanced(string $voucherId): bool
{
    $lines = VoucherLine::query()->where('voucher_id', $voucherId)->get();

    return $lines->sum('dr_paise') === $lines->sum('cr_paise') && $lines->sum('dr_paise') > 0;
}

function padLedger(string $key): int
{
    return app(Books::class)->balance(app(ChartOfAccounts::class)->system($key));
}

it('takes a discount off a purchase bill before it is posted', function () {
    $bill = $this->f->acc->billFor($this->f->acc->receiveLot());
    $this->f->as($this->owner);
    $before = $bill->net_paise;
    expect(fn () => app(PurchaseBillService::class)->setDiscount($bill, $before * 2))->toThrow(BusinessRuleViolation::class, 'less than the bill');

    Livewire::test(ViewPurchaseBill::class, ['record' => $bill->id])->assertOk()->assertActionVisible('discount');
    $bill = app(PurchaseBillService::class)->setDiscount($bill, 500_000);
    expect($bill->net_paise)->toBe($before - 500_000);

    $this->f->as($this->f->acc->accountant);
    $bill = app(PurchaseBillService::class)->post($bill);
    expect(padBalanced($bill->voucher_id))->toBeTrue()->and(padLedger('purchase_discount'))->toBe(-500_000)
        ->and(fn () => app(PurchaseBillService::class)->setDiscount($bill, 0))->toThrow(BusinessRuleViolation::class);
});

it('takes a discount off a sales invoice, with tax on what is left', function () {
    $bill = $this->f->billFor($this->f->loadAndWeigh($this->f->order()));
    $this->f->as($this->owner);
    $before = $bill->total_paise;
    $bill = app(SalesBillService::class)->setDiscount($bill, 1_000_000);
    expect($bill->discount_paise)->toBe(1_000_000)->and($bill->total_paise)->toBeLessThanOrEqual($before - 1_000_000);

    $this->f->as($this->f->acc->accountant);
    $bill = app(SalesBillService::class)->post($bill);
    expect(padBalanced($bill->voucher_id))->toBeTrue()->and(padLedger('sales_discount'))->toBe(1_000_000);
});

it('takes a discount off a quick bill', function () {
    $data = ['kind' => 'sale', 'party_id' => $this->f->multanBuyer->id, 'vehicle_type' => 'truck', 'vehicle_no' => 'TLA-9',
        'lines' => [['product_id' => $this->f->inv->rice->id, 'godown_id' => $this->f->inv->store->id, 'gross_kg' => '4000', 'tare_kg' => '0', 'rate' => '9000']]];
    expect(fn () => app(QuickBills::class)->create($data + ['discount' => '900001']))->toThrow(BusinessRuleViolation::class);

    $bill = app(QuickBills::class)->create($data + ['discount' => '5000']);
    expect($bill->discount_paise)->toBe(500_000)->and($bill->net_paise)->toBe(89_500_000)->and(padBalanced($bill->voucher_id))->toBeTrue()
        ->and(padLedger('sales_discount'))->toBe(500_000);

    // Shown on the buyer's statement with its product, and among the buyer's activities.
    $today = CarbonImmutable::now('Asia/Karachi');
    $report = app(PartyStatementReport::class)->build($this->f->multanBuyer, $today, $today);
    expect(collect($report['lines'])->pluck('product')->filter()->values()->all())->toBe([$bill->lines()->first()->description]);
    $rows = app(PartyActivities::class)->page($this->f->multanBuyer, null, null, 'quick_bills')->items();
    expect(array_column($rows, 'ref'))->toContain($bill->number);
});

it('shows everything of a party in its activities, old records from paper included, and nobody else\'s', function () {
    $entry = $this->f->acc->receiveLot();
    $this->f->as($this->f->acc->accountant);
    $bill = app(PurchaseBillService::class)->post($this->f->acc->billFor($entry));
    $this->f->as($this->owner);
    $old = app(PaperRecords::class)->record(['kind' => 'purchase', 'date' => '2025-07-05', 'party_id' => $this->seller->id, 'paper_number' => 'KH-112',
        'product_id' => $this->f->inv->paddy->id, 'godown_id' => $this->f->inv->silo->id, 'quantity_kg' => '12000', 'rate_per_maund' => '3200']);

    $list = app(PartyActivities::class)->page($this->seller, null, null, perPage: 500);
    $rows = collect($list->items());
    expect($rows->pluck('kind')->unique()->all())->toContain('saudas', 'gate_entries', 'weighments', 'lab_tests', 'purchase_bills', 'vouchers', 'paper_records', 'gate_events')
        ->and($rows->pluck('ref'))->toContain($bill->number, 'KH-112', $entry->number)
        ->and($rows->pluck('id')->duplicates())->toBeEmpty()
        ->and($rows->pluck('at')->all())->toBe($rows->sortByDesc('at')->pluck('at')->values()->all());

    // The old purchase is on the statement of its own date, with the product, and on the transactions page.
    $day = CarbonImmutable::parse('2025-07-05', 'Asia/Karachi');
    $report = app(PartyStatementReport::class)->build($this->seller, $day, $day);
    expect(collect($report['lines'])->pluck('product')->all())->toBe([$this->f->inv->paddy->name])
        ->and($old->fresh()->details['product'])->toBe($this->f->inv->paddy->name);
    Livewire::test(PartyTransactionsPage::class)->set('party', $this->seller->id)->set('period', 'all')->assertSee($this->f->inv->paddy->name);

    // The screen, its filters and its print.
    $page = Livewire::withQueryParams(['party' => $this->seller->id])->test(PartyActivitiesPage::class)->assertOk()->assertSee('KH-112')->assertSee($bill->number);
    $page->set('kind', 'paper_records')->assertSee('KH-112')->assertDontSee($bill->number)
        ->set('kind', '')->set('search', 'kh-112')->assertSee('KH-112')->assertDontSee($entry->number)
        ->set('search', '')->set('to', '2020-01-01')->assertSee('Nothing found.')
        ->set('to', '')->callAction('print')->assertHasNoActionErrors();

    $stranger = Party::query()->create(['code' => 'NEW-1', 'name' => 'New party', 'is_vendor' => true]);
    expect(collect(app(PartyActivities::class)->page($stranger, null, null)->items())->pluck('kind')->unique()->values()->all())->toBe(['parties']);
});

it('opens the statement from the first entry, with a product column', function () {
    app(PaperRecords::class)->record(['kind' => 'purchase', 'date' => '2025-07-05', 'party_id' => $this->seller->id, 'amount' => '640000',
        'product_id' => $this->f->inv->paddy->id, 'godown_id' => $this->f->inv->silo->id, 'quantity_kg' => '8000']);
    Livewire::withQueryParams(['party' => $this->seller->id])->test(PartyStatementPage::class)->assertOk()->assertSee('Product')
        ->callAction('wholeAccount')->assertSet('data.from', '2025-07-05')->assertSee($this->f->inv->paddy->name);
});

it('reports stock between two times of a day and prints it', function () {
    $rice = $this->f->inv->rice;
    $start = CarbonImmutable::now('Asia/Karachi')->subDays(2)->setTime(10, 0);
    $this->travelTo($start);
    $this->f->inv->stock($rice, $this->f->inv->store, '100');
    $this->travelTo($start->addHours(4));
    $this->f->inv->stock($rice, $this->f->inv->store, '30');
    $this->travelBack();
    $in = fn (string $from, string $to) => collect(app(Balances::class)->stock($from, $to, null, null, false))->firstWhere('product', $rice->name)['in_kg'] ?? '0';
    $d = $start->toDateString();
    expect((float) $in("{$d}T09:00", "{$d}T10:00"))->toBe(100.0)
        ->and((float) $in("{$d}T10:01", "{$d}T14:00"))->toBe(30.0)
        ->and((float) $in($d, $d))->toBe(130.0);

    $page = Livewire::test(StockReportPage::class)->assertOk()->set('period', 'today');
    expect($page->get('from'))->toBe(CarbonImmutable::now('Asia/Karachi')->format('Y-m-d').'T00:00');
    $page->set('from', "{$d}T09:00")->assertSet('period', 'custom')->assertSee($rice->name)->callAction('print')->assertHasNoActionErrors();
    $page->set('byGodown', true)->callAction('download')->assertHasNoActionErrors();
});

it('needs neither bags nor weight per bag', function () {
    $this->f->as($this->f->dispatcher);
    $pass = app(GatePasses::class)->issue(['party_name' => 'Aslam', 'vehicle_no' => 'LEA 1234']);
    expect($pass->fresh()->bag_count)->toBeNull()->and($pass->fresh()->total_kg)->toBeNull();
    expect(app(GatePasses::class)->pdf($pass->fresh()))->toStartWith('%PDF');

    $this->f->as($this->owner);
    expect(Product::query()->create(['code' => 'BAG-1', 'name' => 'Bagged rice', 'category' => $this->f->inv->rice->category, 'sale_unit' => 'bag'])->bag_weight_kg)->toBeNull();
});

it('never refreshes the production dashboard by itself', function () {
    $html = $this->get(ProductionDashboardPage::getUrl())->assertOk()->getContent();
    preg_match_all('/wire:poll[^\s>]*/', $html, $polls);
    expect($polls[0])->toBe([]);
    foreach ((new ProductionDashboardPage)->getWidgets() as $widget) {
        expect(Livewire::test($widget)->assertOk()->html())->not->toContain('wire:poll');
    }
});
