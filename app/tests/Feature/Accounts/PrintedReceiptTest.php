<?php

declare(strict_types=1);

use App\Domain\Accounts\PartyStatementReport;
use App\Domain\Accounts\PrintedReceipts;
use App\Domain\Accounts\PurchaseBillService;
use App\Domain\Documents\DocumentVerifier;
use App\Domain\Documents\RecordDocuments;
use App\Domain\Documents\ScreenPrinter;
use App\Domain\Gate\GatePasses;
use App\Domain\Gate\GateService;
use App\Domain\Gate\SlipRenderer;
use App\Domain\Sales\QuickBills;
use App\Domain\Sales\SalesBillService;
use App\Domain\Sales\SalesDocuments;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Pages\PartyActivitiesPage;
use App\Filament\Pages\PartyStatementPage;
use App\Filament\Pages\PartyTransactionsPage;
use App\Filament\Resources\Accounts\PaymentResource\Pages\CreatePayment;
use App\Filament\Resources\Accounts\PaymentResource\Pages\ListPayments;
use App\Filament\Resources\Accounts\PurchaseBillResource\Pages\ListPurchaseBills;
use App\Filament\Resources\Accounts\PurchaseBillResource\Pages\ViewPurchaseBill;
use App\Filament\Resources\Accounts\VoucherResource\Pages\ListVouchers;
use App\Filament\Resources\Gate\GateEntryResource\Pages\ViewGateEntry;
use App\Filament\Resources\Gate\GatePassResource\Pages\ManageGatePasses;
use App\Filament\Resources\Sales\QuickBillResource\Pages\ListQuickBills;
use App\Filament\Resources\Sales\QuickBillResource\Pages\ViewQuickBill;
use App\Filament\Resources\Sales\SalesBillResource\Pages\ListSalesBills;
use App\Filament\Resources\Sales\SalesBillResource\Pages\ViewSalesBill;
use App\Models\Accounts\Payment;
use App\Models\Accounts\Voucher;
use App\Models\AuditLog;
use App\Models\Gate\GateEntry;
use App\Models\Gate\GateEvent;
use App\Models\Gate\GatePass;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\StreamReader;
use Tests\Support\Make;
use Tests\Support\SalesFixtures;

beforeEach(function () {
    $this->f = new SalesFixtures(Make::entity('PRN'));
    $this->owner = $this->f->acc->owner;
    $this->seller = $this->f->inv->gate->seller;
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->owner, 'web')->withSession(Make::webSession($this->owner));
    $this->f->as($this->owner);
    $this->today = CarbonImmutable::now('Asia/Karachi')->startOfDay();
});

function prnQuick(object $t, array $more = []): mixed
{
    return app(QuickBills::class)->create($more + ['kind' => 'sale', 'party_id' => $t->f->multanBuyer->id, 'vehicle_type' => 'truck', 'vehicle_no' => 'TLA-9',
        'lines' => [['product_id' => $t->f->inv->rice->id, 'godown_id' => $t->f->inv->store->id, 'gross_kg' => '400', 'tare_kg' => '0', 'rate' => '9000']]]);
}

it('keeps the printed receipt number of a gate pass beside its own serial, with a date typed by hand', function () {
    $date = $this->today->subDays(2);
    Livewire::test(ManageGatePasses::class)->callAction('create', ['purpose' => 'other', 'party_name' => 'Aslam', 'vehicle_no' => 'LEA 1234',
        'pass_date' => $date->toDateString(), 'printed_receipt_no' => 'GP-55'])->assertHasNoActionErrors();
    $pass = GatePass::query()->sole();
    expect($pass->serial)->not->toBe('GP-55')->and($pass->serial)->not->toBeEmpty()
        ->and($pass->printedReceipt->number)->toBe('GP-55')->and($pass->date()->toDateString())->toBe($date->toDateString())
        ->and($pass->snapshot()['date'])->toBe($date->toDateString())
        ->and(app(GatePasses::class)->pdf($pass))->toStartWith('%PDF')
        ->and(fn () => app(GatePasses::class)->issue(['party_name' => 'A', 'vehicle_no' => 'B 1', 'pass_date' => $this->today->addDay()->toDateString()]))
        ->toThrow(BusinessRuleViolation::class, 'future');

    // Without a date it is today's; a pass made before the date field counts on the day it was issued.
    $now = app(GatePasses::class)->issue(['party_name' => 'Bashir', 'vehicle_no' => 'LEB 1']);
    $old = GatePass::query()->create(['serial' => 'OLD-1', 'party_name' => 'Old pass', 'vehicle_no' => 'OLD 1', 'purpose' => 'other', 'created_at' => $this->today->subDay()->addHours(2)->utc()]);
    expect($now->date()->toDateString())->toBe($this->today->toDateString())->and($old->snapshot())->not->toHaveKey('date');

    Livewire::test(ManageGatePasses::class)->filterTable('dates', ['period' => 'today'])->assertCanSeeTableRecords([$now])->assertCanNotSeeTableRecords([$pass, $old])
        ->filterTable('dates', ['period' => 'yesterday'])->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$pass, $now])
        ->filterTable('dates', ['period' => 'day_before'])->assertCanSeeTableRecords([$pass])->assertCanNotSeeTableRecords([$old, $now])
        ->resetTableFilters()->searchTable('GP-55')->assertCanSeeTableRecords([$pass])->assertCanNotSeeTableRecords([$old, $now])
        ->callTableAction('printedReceipt', $pass, ['printed_receipt_no' => 'GP-56'])->assertHasNoTableActionErrors();
    expect($pass->fresh()->printedReceipt->number)->toBe('GP-56')
        ->and(AuditLog::query()->where('action', 'receipt.printed_number')->where('subject_id', $pass->id)->count())->toBe(2);
});

it('keeps it on payments made and received, and shows it on the party account', function () {
    Livewire::test(CreatePayment::class)->fillForm(['party_id' => $this->seller->id, 'mode' => 'cash'])
        ->fillForm(['from_ledger_id' => $this->f->acc->bank->newQuery()->where('system_key', 'cash')->value('id'), 'payment_date' => $this->today->toDateString(),
            'amount' => '5000', 'printed_receipt_no' => 'PAY 101'])->call('create')->assertHasNoFormErrors();
    $payment = Payment::query()->sole();
    expect($payment->number)->not->toBe('PAY 101')->and($payment->printedReceipt->number)->toBe('PAY 101');

    Livewire::test(ListPayments::class)->assertSee('PAY 101')
        ->callAction('receive', ['party_id' => $this->seller->id, 'into' => $this->f->acc->bank->id, 'date' => $this->today->toDateString(), 'amount' => '700', 'printed_receipt_no' => 'REC-9'])
        ->assertHasNoActionErrors();
    $receipt = Voucher::query()->where('type', 'receipt')->sole();
    expect($receipt->printedReceipt->number)->toBe('REC-9');
    Livewire::test(ListVouchers::class)->assertSee('REC-9')->searchTable('REC-9')->assertCanSeeTableRecords([$receipt]);
    expect(app(RecordDocuments::class)->pdf('voucher', $receipt))->toStartWith('%PDF');

    // The party's account: both numbers, search by it, and correcting it from the row.
    $page = Livewire::withQueryParams(['party' => $this->seller->id])->test(PartyTransactionsPage::class)->assertSee('REC-9')->assertSee('PAY 101')
        ->set('search', 'rec-9')->assertSee($receipt->number)->assertDontSee('PAY 101')->set('search', '')
        ->callAction('printedReceipt', ['printed_receipt_no' => 'REC-10'], ['voucher' => $receipt->id])->assertHasNoActionErrors();
    $page->assertSee('REC-10')->callAction('print')->assertHasNoActionErrors()->assertDispatched('rm-print')->set('period', 'day_before')->assertDontSee('REC-10');
    $lines = app(PartyStatementReport::class)->build($this->seller, $this->today, $this->today)['lines'];
    expect(array_column($lines, 'receipt_no'))->toEqualCanonicalizing(['PAY 101', 'REC-10']);
    Livewire::withQueryParams(['party' => $this->seller->id])->test(PartyStatementPage::class)->assertSee('REC-10')
        ->set('data.period', 'yesterday')->assertSet('data.from', $this->today->subDay()->toDateString())->assertSet('data.to', $this->today->subDay()->toDateString())->assertDontSee('REC-10')
        ->set('data.period', 'today')->callAction('print')->assertHasNoActionErrors();
    Livewire::withQueryParams(['party' => $this->seller->id])->test(PartyActivitiesPage::class)->set('period', 'day_before')
        ->assertSet('from', $this->today->subDays(2)->toDateString())->assertSet('to', $this->today->subDays(2)->toDateString());
});

it('keeps it on purchase, sales and quick bills, also after posting', function () {
    $purchase = $this->f->acc->billFor($this->f->acc->receiveLot());
    $this->f->as($this->f->acc->accountant);
    $purchase = app(PurchaseBillService::class)->post($purchase);
    $sale = $this->f->billFor($this->f->loadAndWeigh($this->f->order()));
    $this->f->as($this->owner);
    $number = $purchase->number;
    Livewire::test(ViewPurchaseBill::class, ['record' => $purchase->id])->callAction('printedReceipt', ['printed_receipt_no' => 'P-7'])->assertHasNoActionErrors()->assertSee('P-7');
    Livewire::test(ViewSalesBill::class, ['record' => $sale->id])->callAction('printedReceipt', ['printed_receipt_no' => 'S-8'])->assertHasNoActionErrors()->assertSee('S-8');
    expect($purchase->fresh()->number)->toBe($number)->and($purchase->fresh()->printedReceipt->number)->toBe('P-7')
        // The bill's voucher shows the bill's number.
        ->and(app(PrintedReceipts::class)->forVouchers([Voucher::query()->find($purchase->voucher_id)->number]))->toBe([Voucher::query()->find($purchase->voucher_id)->number => 'P-7']);
    Livewire::test(ListPurchaseBills::class)->assertSee('P-7')->filterTable('dates', ['period' => 'last_month'])->assertCanNotSeeTableRecords([$purchase]);
    Livewire::test(ListSalesBills::class)->assertSee('S-8');

    $quick = prnQuick($this, ['printed_receipt_no' => 'Q-1']);
    $before = prnQuick($this, ['billed_at' => $this->today->subDay()->format('Y-m-d').' 23:30']);
    expect($quick->printedReceipt->number)->toBe('Q-1')->and(app(RecordDocuments::class)->pdf('quick_bill', $quick))->toStartWith('%PDF');
    $list = Livewire::test(ListQuickBills::class)->filterTable('dates', ['period' => 'yesterday'])->assertCanSeeTableRecords([$before])->assertCanNotSeeTableRecords([$quick])
        ->filterTable('dates', ['from' => $this->today->toDateString(), 'to' => $this->today->toDateString()])->assertCanSeeTableRecords([$quick])->assertCanNotSeeTableRecords([$before]);
    expect(app(ScreenPrinter::class)->table($list->instance(), 'Quick bills'))->toStartWith('%PDF');
    $list->call('printScreen')->assertDispatched('rm-print');

    // Money taken on the bill has a receipt of its own.
    Livewire::test(ViewQuickBill::class, ['record' => $quick->id])->callAction('settle', ['amount' => '1000', 'mode' => 'cash', 'printed_receipt_no' => 'Q-PAY'])->assertHasNoActionErrors();
    $paid = Voucher::query()->where('type', 'receipt')->where('source_id', $quick->id)->sole();
    expect($paid->receiptOwner()->printedReceipt->number)->toBe('Q-PAY')->and($quick->fresh()->printedReceipt->number)->toBe('Q-1');
});

it('refuses odd numbers and people without the right, notices a repeated one, and can remove it', function () {
    $service = app(PrintedReceipts::class);
    $a = prnQuick($this);
    $b = prnQuick($this);
    $service->set($a, '77');
    $service->set($b, ' 77 ');
    expect($service->isRepeated($b))->toBeTrue()->and($b->printedReceipt->number)->toBe('77');
    expect(fn () => $service->set($a, '<script>'))->toThrow(BusinessRuleViolation::class);
    $service->set($b, '');
    expect($b->fresh()->printedReceipt)->toBeNull()->and($service->isRepeated($a))->toBeFalse();

    $this->f->as($this->f->dispatcher);   // no ledger.post
    $voucher = Voucher::query()->where('type', '<>', 'sales')->first() ?? Voucher::query()->find($a->voucher_id);
    expect(PrintedReceipts::canSet($voucher))->toBeFalse();
});

it('keeps a printed receipt number and a typed date on the gate pass of a sales dispatch', function () {
    $sale = $this->f->billFor($this->f->loadAndWeigh($this->f->order()));
    $this->f->as($this->owner);
    app(SalesBillService::class)->post($sale);
    $date = $this->today->subDay();
    $page = Livewire::test(ViewGateEntry::class, ['record' => $sale->gate_entry_id])
        ->callAction('gatePass', ['pass_date' => $date->toDateString(), 'printed_receipt_no' => 'SGP-1'])->assertHasNoActionErrors();
    $entry = GateEntry::query()->findOrFail($sale->gate_entry_id);
    $pass = $entry->dispatchGatePass;
    expect($pass->data['number'])->not->toBe('SGP-1')->and($pass->data['date'])->toBe($date->toDateString())->and($pass->printedReceipt->number)->toBe('SGP-1');
    $page->assertSee('SGP-1')->callAction('printedReceipt', ['printed_receipt_no' => 'SGP-2'])->assertHasNoActionErrors()->assertSee('SGP-2');
    expect($pass->fresh()->printedReceipt->number)->toBe('SGP-2')->and(app(SalesDocuments::class)->gatePassPdf($entry))->toStartWith('%PDF');

    // The number can change later without spoiling the code already printed; the date is part of it.
    $code = SlipRenderer::verificationCode($entry->id, $pass->data);
    expect(app(DocumentVerifier::class)->verify($pass->data['number'], $code)['facts']['Date'])->toBe($date->format('d M Y'));

    // A pass made before the date field keeps its day of issue; other steps of the vehicle have no receipt.
    $old = new GateEvent(['event' => 'gate_pass_issued', 'data' => ['number' => 'X'], 'occurred_at' => $this->today->addHours(3)->utc()]);
    expect($old->passDate()->toDateString())->toBe($this->today->toDateString())
        ->and(PrintedReceipts::canSet($entry->events()->where('event', 'slip_issued')->first()))->toBeFalse()
        ->and(fn () => app(GateService::class)->issueGatePass($entry, $this->today->addDay()->toDateString()))->toThrow(BusinessRuleViolation::class, 'future');
});

it('prints every gate pass of a date with one click, those of sales dispatches too', function () {
    $pages = fn (string $pdf) => (new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]))->setSourceFile(StreamReader::createByString($pdf));
    $passes = app(GatePasses::class);
    $yesterday = $this->today->subDay();
    foreach (['A 1', 'A 2', 'A 3'] as $vehicle) {
        $made[] = $passes->issue(['party_name' => 'Aslam', 'vehicle_no' => $vehicle, 'pass_date' => $yesterday->toDateString()]);
    }
    $passes->cancel($made[2], 'Wrong vehicle');
    $passes->issue(['party_name' => 'Bashir', 'vehicle_no' => 'B 1']);
    GatePass::query()->create(['serial' => 'OLD-1', 'party_name' => 'Old pass', 'vehicle_no' => 'OLD 1', 'purpose' => 'other', 'created_at' => $yesterday->addHours(2)->utc()]);
    $sale = $this->f->billFor($this->f->loadAndWeigh($this->f->order()));
    $this->f->as($this->owner);
    app(SalesBillService::class)->post($sale);
    app(GateService::class)->issueGatePass(GateEntry::query()->findOrFail($sale->gate_entry_id), $yesterday->toDateString());

    // Yesterday: two valid, one from before the date field, one of a dispatch; the cancelled one is left out.
    $print = $passes->pdfOfDates($yesterday, $yesterday);
    expect($print['count'])->toBe(4)->and($print['cancelled'])->toBe(1)->and($pages($print['pdf']))->toBe(4)
        ->and($passes->pdfOfDates($this->today, $yesterday)['count'])->toBe(5)
        ->and($passes->pdfOfDates($this->today, $this->today)['count'])->toBe(1);

    Livewire::test(ManageGatePasses::class)->callAction('print_yesterday')->assertDispatched('rm-print')->assertNotified();
    Livewire::test(ManageGatePasses::class)->callAction('print_day_before')->assertNotDispatched('rm-print')->assertNotified();
    Livewire::test(ManageGatePasses::class)->callAction('print_dates', ['from' => $yesterday->toDateString()])->assertHasNoActionErrors()->assertDispatched('rm-print');

    $this->f->as($this->f->acc->accountant);
    if (! GatePasses::canIssue()) {
        expect(fn () => $passes->pdfOfDates($yesterday, $yesterday))->toThrow(BusinessRuleViolation::class);
    }
});
