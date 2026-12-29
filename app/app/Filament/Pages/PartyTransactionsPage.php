<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Accounts\AccountReports;
use App\Domain\Accounts\PartyStatementReport;
use App\Domain\Accounts\VoucherProducts;
use App\Domain\Documents\PdfRenderer;
use App\Domain\Documents\PrintDelivery;
use App\Domain\Saas\DataVisibility;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Support\ExportGuard;
use App\Filament\Support\PrintedReceiptField;
use App\Models\Accounts\LedgerAccount;
use App\Models\Accounts\Voucher;
use App\Models\Entity;
use App\Models\LoginAccount;
use App\Models\Masters\Party;
use App\Support\Export\XlsxWriter;
use App\Support\Values\Money;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Accounts → Party transactions: every entry on one party's account, the way a bank shows an account — date, number,
 * what it was, money out (debit) and in (credit), and the balance after each — with the opening and closing balance,
 * a search, money in / out, and Excel. From the posted books only.
 */
class PartyTransactionsPage extends Page
{
    use TranslatesLabels;

    protected static ?string $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $navigationGroup = 'Accounts';

    protected static ?string $navigationLabel = 'Party transactions';

    protected static ?string $title = 'Party transaction history';

    protected static ?string $slug = 'accounts/party-transactions';

    protected static ?int $navigationSort = 25;

    protected static string $view = 'filament.pages.party-transactions';

    public ?string $party = null;

    public string $period = '30d';

    public ?string $from = null;

    public ?string $to = null;

    public string $direction = '';

    public string $search = '';

    /** What each kind of voucher is, in words. */
    public const KINDS = ['purchase' => 'Purchase bill', 'payment' => 'Payment made', 'receipt' => 'Payment received', 'journal' => 'Journal',
        'contra' => 'Contra', 'debit_note' => 'Debit note', 'credit_note' => 'Credit note', 'opening' => 'Opening balance', 'sales' => 'Sales invoice'];

    public static function canAccess(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('ledger.view');
    }

    public function mount(): void
    {
        $asked = request()->query('party');
        $this->party = is_string($asked) && Party::query()->whereKey($asked)->exists() ? $asked : null;
    }

    /** @return array<string, string> */
    public function parties(): array
    {
        return Party::query()->orderBy('name')->get(['id', 'name', 'code'])->mapWithKeys(fn (Party $p) => [$p->id => $p->name.' ('.$p->code.')'])->all();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the period, in Pakistan dates */
    public function range(): array
    {
        $now = CarbonImmutable::now('Asia/Karachi');
        $date = fn (?string $d, CarbonImmutable $else) => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 ? CarbonImmutable::parse($d, 'Asia/Karachi') : $else;

        return match ($this->period) {
            'today' => [$now->startOfDay(), $now->endOfDay()],
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'day_before' => [$now->subDays(2)->startOfDay(), $now->subDays(2)->endOfDay()],
            '7d' => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
            'month' => [$now->startOfMonth(), $now->endOfDay()],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'year' => [$now->month >= 7 ? $now->setDate($now->year, 7, 1)->startOfDay() : $now->setDate($now->year - 1, 7, 1)->startOfDay(), $now->endOfDay()],
            'all' => [CarbonImmutable::parse('2000-01-01', 'Asia/Karachi'), $now->endOfDay()],
            'custom' => [$date($this->from, $now->subDays(29))->startOfDay(), $date($this->to, $now)->endOfDay()],
            default => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
        };
    }

    /**
     * The party's account for the period: opening, each entry with its balance after, closing, and the totals.
     *
     * @return array{party: ?Party, opening: int, closing: int, standing: string, lines: list<array<string, mixed>>, total_dr: int, total_cr: int, from: CarbonImmutable, to: CarbonImmutable}|null
     */
    public function account(): ?array
    {
        $party = $this->party !== null ? Party::query()->find($this->party) : null;
        if ($party === null) {
            return null;
        }
        [$from, $to] = $this->range();
        $from = CarbonImmutable::instance(DataVisibility::clampDate($from, 'accounts'));
        $ledger = LedgerAccount::query()->where('party_id', $party->id)->first();
        $book = $ledger === null ? ['opening' => 0, 'closing' => 0, 'lines' => []] : app(AccountReports::class)->ledgerStatement($ledger, $from, $to);
        $book['lines'] = app(VoucherProducts::class)->addTo($book['lines']);
        $term = mb_strtolower(trim($this->search));
        $vouchers = Voucher::query()->whereIn('number', array_column($book['lines'], 'number'))->pluck('id', 'number');
        $lines = array_values(array_filter(array_map(fn (array $l) => $l + [
            'kind' => self::KINDS[$l['type']] ?? ucfirst((string) $l['type']),
            'voucher_id' => $vouchers[$l['number']] ?? null,
        ], $book['lines']), fn (array $l) => ($this->direction === '' || ($this->direction === 'out' ? $l['dr'] > 0 : $l['cr'] > 0))
            && ($term === '' || str_contains(mb_strtolower($l['number'].' '.$l['kind'].' '.$l['narration'].' '.$l['memo'].' '.$l['product'].' '.$l['receipt_no']), $term))));

        return ['party' => $party, 'opening' => (int) $book['opening'], 'closing' => (int) $book['closing'],
            'standing' => PartyStatementReport::standing((int) $book['closing']), 'lines' => array_reverse($lines),
            'total_dr' => array_sum(array_column($lines, 'dr')), 'total_cr' => array_sum(array_column($lines, 'cr')), 'from' => $from, 'to' => $to];
    }

    /** "Rs 1,20,000 Dr" — Dr: the party owes the mill; Cr: the mill owes the party. */
    public static function balance(int $paise): string
    {
        return $paise === 0 ? 'Rs 0' : Money::paise(abs($paise))->format().($paise > 0 ? ' Dr' : ' Cr');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')
                ->visible(fn () => $this->party !== null && ExportGuard::allowed())
                ->action(function (): void {
                    $a = $this->account() ?? abort(404);
                    $rs = fn (int $p) => $p === 0 ? '' : Money::paise($p)->grouped();
                    $rows = array_map(fn (array $l) => [CarbonImmutable::parse($l['date'])->format('d M Y'), $l['number'], (string) $l['receipt_no'], $l['kind'], trim($l['narration'].' '.$l['memo']),
                        (string) $l['product'], $rs((int) $l['dr']), $rs((int) $l['cr']), self::balance((int) $l['balance'])], array_reverse($a['lines']));
                    $pdf = app(PdfRenderer::class)->render('reports.screen', ['title' => 'Party transactions', 'sheet' => [
                        'title' => 'Party transactions', 'fields' => [],
                        'lines' => array_values(array_filter([
                            "Party: {$a['party']->name} ({$a['party']->code})",
                            'Period: '.$a['from']->format('d M Y').' to '.$a['to']->format('d M Y'),
                            trim($this->search) !== '' ? 'Search: '.trim($this->search) : null,
                            'Opening balance: '.self::balance($a['opening']).' · Closing balance: '.self::balance($a['closing']).' · '.$a['standing'],
                        ])),
                        'columns' => ['Date', 'Number', 'Printed receipt no.', 'Type', 'Description', 'Product', 'Debit (Rs)', 'Credit (Rs)', 'Balance'],
                        'rows' => [...$rows, ['', '', '', 'TOTAL', '', '', $rs($a['total_dr']), $rs($a['total_cr']), self::balance($a['closing'])]],
                    ]], Entity::query()->find($a['party']->entity_id), 'A4-L');
                    PrintDelivery::toPrinter($this, $pdf, 'transactions-'.$a['party']->code.'.pdf');
                }),
            Action::make('excel')->label(__('Excel'))->icon('heroicon-o-table-cells')->color('gray')
                ->visible(fn () => $this->party !== null && ExportGuard::allowed())
                ->action(function (): ?StreamedResponse {
                    $a = $this->account();
                    if ($a === null) {
                        return null;
                    }
                    $rows = array_map(fn (array $l) => [$l['date'], $l['number'], (string) $l['receipt_no'], $l['kind'], trim($l['narration'].' '.$l['memo']), (string) $l['product'],
                        $l['dr'] / 100, $l['cr'] / 100, self::balance((int) $l['balance'])], array_reverse($a['lines']));
                    $bytes = XlsxWriter::build('Transactions', ['Date', 'Number', 'Printed receipt no.', 'Type', 'Description', 'Product', 'Debit (Rs)', 'Credit (Rs)', 'Balance'],
                        [['', '', '', 'Opening balance', '', '', '', '', self::balance($a['opening'])], ...$rows, ['', '', '', 'Closing balance', '', '', $a['total_dr'] / 100, $a['total_cr'] / 100, self::balance($a['closing'])]]);

                    return response()->streamDownload(fn () => print $bytes, 'transactions-'.$a['party']->code.'-'.$a['from']->toDateString().'-'.$a['to']->toDateString().'.xlsx',
                        ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
                }),
            Action::make('activities')->label(__('Party activities'))->icon('heroicon-o-clock')->color('gray')
                ->visible(fn () => $this->party !== null)
                ->url(fn () => PartyActivitiesPage::getUrl().'?party='.$this->party),
            Action::make('statement')->label(__('Statement (PDF / share)'))->icon('heroicon-o-document-text')->color('gray')
                ->visible(fn () => $this->party !== null && PartyStatementPage::canAccess())
                ->url(fn () => PartyStatementPage::getUrl().'?party='.$this->party),
        ];
    }

    /** Writes the number of the paper receipt on one entry of the account (opened from its row). */
    public function printedReceiptAction(): Action
    {
        $voucher = fn (array $arguments): ?Voucher => is_string($arguments['voucher'] ?? null) ? Voucher::query()->find($arguments['voucher']) : null;

        return Action::make('printedReceipt')->modalHeading(__('Printed receipt no.'))
            ->fillForm(fn (array $arguments) => [PrintedReceiptField::NAME => ($v = $voucher($arguments)) !== null ? PrintedReceiptField::current($v) : null])
            ->form([PrintedReceiptField::input()])
            ->action(function (array $arguments, array $data) use ($voucher): void {
                $v = $voucher($arguments) ?? abort(404);
                PrintedReceiptField::save($v, $data[PrintedReceiptField::NAME] ?? null, true);
            });
    }

    public static function writesReceipts(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('ledger.post');
    }

    /** @return array<string, string> the period choices */
    public function periods(): array
    {
        return ['today' => 'Today', 'yesterday' => 'Yesterday', 'day_before' => 'Day before yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'month' => 'This month',
            'last_month' => 'Last month', 'year' => 'This financial year', 'all' => 'All time', 'custom' => 'Custom dates'];
    }
}
