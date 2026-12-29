<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Documents\PdfRenderer;
use App\Domain\Documents\PrintDelivery;
use App\Domain\Masters\PartyActivities;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Accounts\PaperRecordResource;
use App\Filament\Resources\Accounts\PaymentResource;
use App\Filament\Resources\Accounts\PurchaseBillResource;
use App\Filament\Resources\Accounts\VoucherResource;
use App\Filament\Resources\Gate\GateEntryResource;
use App\Filament\Resources\Procurement\SaudaResource;
use App\Filament\Resources\Sales\QuickBillResource;
use App\Filament\Resources\Sales\SalesBillResource;
use App\Models\Entity;
use App\Models\LoginAccount;
use App\Models\Masters\Party;
use App\Support\Periods;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

/**
 * Accounts → Party activities: everything done with one party, like the audit log for that party alone (PartyActivities),
 * old records from paper included. What changed (old → new values) shows to people who may see the audit log.
 */
class PartyActivitiesPage extends Page
{
    use TranslatesLabels;
    use WithPagination;

    private const PRINT_LIMIT = 1000;

    /** Where a record of each kind opens. */
    private const RESOURCES = [
        'saudas' => SaudaResource::class, 'gate_entries' => GateEntryResource::class, 'gate_events' => GateEntryResource::class,
        'purchase_bills' => PurchaseBillResource::class, 'sales_bills' => SalesBillResource::class, 'quick_bills' => QuickBillResource::class,
        'payments' => PaymentResource::class, 'vouchers' => VoucherResource::class, 'paper_records' => PaperRecordResource::class,
    ];

    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationGroup = 'Accounts';

    protected static ?string $navigationLabel = 'Party activities';

    protected static ?string $title = 'Party activities';

    protected static ?string $slug = 'accounts/party-activities';

    protected static ?int $navigationSort = 26;

    protected static string $view = 'filament.pages.party-activities';

    #[Url]
    public ?string $party = null;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $kind = '';

    #[Url]
    public string $search = '';

    /** Ready-made period; only fills the two dates. */
    public string $period = '';

    public static function canAccess(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && ! $me->isPlatformAdmin() && ($me->hasPermission('ledger.view') || $me->hasPermission('audit.view'));
    }

    public static function showsChanges(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('audit.view');
    }

    public function updated(string $property): void
    {
        if ($property === 'period' && $this->period !== 'custom') {
            $range = Periods::range($this->period);
            [$this->from, $this->to] = $range === null ? ['', ''] : [$range[0]->toDateString(), $range[1]->toDateString()];
            $this->resetPage();
        }
        if (in_array($property, ['from', 'to'], true)) {
            $this->period = 'custom';
        }
        if (in_array($property, ['party', 'from', 'to', 'kind', 'search'], true)) {
            $this->resetPage();
        }
    }

    /** @return array<string, string> */
    public function parties(): array
    {
        return Party::query()->orderBy('name')->get(['id', 'name', 'code'])->mapWithKeys(fn (Party $p) => [$p->id => $p->name.' ('.$p->code.')'])->all();
    }

    public function selected(): ?Party
    {
        return $this->party !== null && preg_match('/^[0-9a-f-]{36}$/i', $this->party) === 1 ? Party::query()->find($this->party) : null;
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>>|null */
    public function activities(int $perPage = 50, ?int $page = null): ?LengthAwarePaginator
    {
        $party = $this->selected();

        return $party === null ? null : app(PartyActivities::class)->page($party, $this->day($this->from), $this->day($this->to),
            isset(PartyActivities::kinds()[$this->kind]) ? $this->kind : '', $this->search, $perPage, $page ?? (int) $this->getPage());
    }

    /** @param  array<string, mixed>  $row */
    public function linkOf(array $row): ?string
    {
        $resource = self::RESOURCES[$row['kind']] ?? null;

        return $resource !== null && $resource::hasPage('view') && $resource::canViewAny() ? $resource::getUrl('view', ['record' => $row['subject_id']]) : null;
    }

    private function day(string $date): ?CarbonImmutable
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::parse($date, 'Asia/Karachi') : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')->visible(fn () => $this->selected() !== null)
                ->action(function (): void {
                    $party = $this->selected() ?? abort(404);
                    $list = $this->activities(self::PRINT_LIMIT, 1) ?? abort(404);
                    $pdf = app(PdfRenderer::class)->render('reports.screen', ['title' => 'Party activities', 'sheet' => [
                        'title' => 'Party activities', 'fields' => [],
                        'lines' => [
                            "Party: {$party->name} ({$party->code})",
                            'Period: '.($this->day($this->from)?->format('d M Y') ?? 'the beginning').' to '.($this->day($this->to)?->format('d M Y') ?? 'today'),
                            $list->total() > self::PRINT_LIMIT ? 'The newest '.self::PRINT_LIMIT.' of '.$list->total().' activities; choose dates to print the others.' : $list->total().' activities',
                        ],
                        'columns' => ['When', 'What', 'Activity', 'Number', 'Amount', 'Details', 'Who'],
                        'rows' => array_map(fn (array $r) => [$r['at']->format('d M Y H:i'), $r['label'], $r['action'], $r['ref'] ?? '', $r['amount'] ?? '', $r['info'] ?? '', $r['who'] ?? 'system'], $list->items()),
                    ]], Entity::query()->find($party->entity_id), 'A4-L');
                    PrintDelivery::toPrinter($this, $pdf, 'party-activities-'.$party->code.'.pdf');
                }),
            Action::make('statement')->label(__('Party statement'))->icon('heroicon-o-document-text')->color('gray')
                ->visible(fn () => $this->selected() !== null && PartyStatementPage::canAccess())
                ->url(fn () => PartyStatementPage::getUrl().'?party='.$this->party),
        ];
    }
}
