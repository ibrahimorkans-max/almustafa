<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Documents\PdfRenderer;
use App\Domain\Documents\PrintDelivery;
use App\Domain\Reports\Balances;
use App\Domain\Tenancy\TenantContext;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\StockBalanceResource;
use App\Filament\Support\ExportGuard;
use App\Models\Entity;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stock & production → Stock report: paddy, rice and every other stock item for any dates — opening, in, out and
 * closing, in kg and maund, all godowns together or each one — from the stock ledger.
 */
class StockReportPage extends Page
{
    use TranslatesLabels;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $navigationGroup = 'Stock & production';

    protected static ?string $navigationLabel = 'Stock report';

    protected static ?string $title = 'Stock report';

    protected static ?string $slug = 'stock-report';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.stock-report';

    public string $period = 'custom';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $godown = '';

    #[Url(as: 'by_godown')]
    public bool $byGodown = false;

    public static function canAccess(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('stock.view');
    }

    public function mount(): void
    {
        [$this->from, $this->to] = $this->range();
    }

    /** A ready-made period; "custom" leaves the dates and times to be typed. */
    public function updatedPeriod(): void
    {
        $now = CarbonImmutable::now('Asia/Karachi');
        [$from, $to] = match ($this->period) {
            'today' => [$now->startOfDay(), $now],
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'day_before' => [$now->subDays(2)->startOfDay(), $now->subDays(2)->endOfDay()],
            'last_24h' => [$now->subDay(), $now],
            '7d' => [$now->subDays(6)->startOfDay(), $now],
            'month' => [$now->startOfMonth(), $now],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            default => [null, null],
        };
        if ($from !== null && $to !== null) {
            [$this->from, $this->to] = [$from->format('Y-m-d\TH:i'), $to->format('Y-m-d\TH:i')];
        }
    }

    public function updatedFrom(): void
    {
        $this->period = 'custom';
    }

    public function updatedTo(): void
    {
        $this->period = 'custom';
    }

    /** @return array<string, string> */
    public function periods(): array
    {
        return ['today' => 'Today', 'yesterday' => 'Yesterday', 'day_before' => 'Day before yesterday', 'last_24h' => 'Last 24 hours', '7d' => 'Last 7 days', 'month' => 'This month', 'last_month' => 'Last month',
            'custom' => 'Custom dates and times'];
    }

    /** @return array{0: string, 1: string} from and to with their times, the earlier one first */
    public function range(): array
    {
        $now = CarbonImmutable::now('Asia/Karachi');
        $from = $this->moment($this->from, '00:00') ?? $now->startOfMonth()->format('Y-m-d\TH:i');
        $to = $this->moment($this->to, '23:59') ?? $now->endOfDay()->format('Y-m-d\TH:i');

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        [$from, $to] = $this->range();

        return app(Balances::class)->stock($from, $to, in_array($this->category, Product::CATEGORIES, true) ? $this->category : null, $this->godownId(), $this->byGodown);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')
                ->action(function (): void {
                    PrintDelivery::toPrinter($this, $this->pdf(), $this->fileName());
                }),
            Action::make('download')->label(__('Download PDF'))->icon('heroicon-o-arrow-down-tray')->color('gray')->visible(fn () => ExportGuard::allowed())
                ->action(function (): StreamedResponse {
                    $pdf = $this->pdf();

                    return response()->streamDownload(fn () => print $pdf, $this->fileName(), ['Content-Type' => 'application/pdf']);
                }),
        ];
    }

    private function pdf(): string
    {
        [$from, $to] = array_map(fn (string $d) => CarbonImmutable::parse($d, 'Asia/Karachi'), $this->range());
        $entity = app(TenantContext::class)->entityId();

        return app(PdfRenderer::class)->render('reports.stock', [
            'title' => 'Stock report', 'rows' => $this->rows(), 'from' => $from, 'to' => $to, 'byGodown' => $this->byGodown,
            'labels' => StockBalanceResource::CATEGORY_LABELS, 'category' => $this->category,
            'godownName' => $this->godownId() !== null ? Godown::query()->find($this->godownId())?->name : null,
        ], $entity === null ? null : Entity::query()->find($entity));
    }

    private function fileName(): string
    {
        return 'stock-report-'.str_replace(['T', ':'], ['-', ''], implode('-to-', $this->range())).'.pdf';
    }

    private function godownId(): ?string
    {
        return preg_match('/^[0-9a-f-]{36}$/i', $this->godown) === 1 ? $this->godown : null;
    }

    /** "2026-12-01" or "2026-12-01T08:30" as a date and time; null when it is neither. */
    private function moment(string $value, string $time): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(T([01]\d|2[0-3]):[0-5]\d)?(:\d{2})?$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return strlen($value) > 10 ? substr($value, 0, 16) : "{$value}T{$time}";
    }
}
