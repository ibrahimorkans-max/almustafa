<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gate\GatePassResource\Pages;

use App\Domain\Documents\PrintDelivery;
use App\Domain\Gate\GatePasses;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Gate\GatePassResource;
use App\Filament\Support\PrintedReceiptField;
use App\Filament\Support\WhatsAppFileButton;
use App\Models\Gate\GatePass;
use App\Models\LoginAccount;
use App\Support\Periods;
use Carbon\CarbonImmutable;
use Filament\Actions\Action as HeaderAction;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Tables\Actions\Action;
use Livewire\Component;

class ManageGatePasses extends ManageRecords
{
    use TranslatesLabels;

    protected static string $resource = GatePassResource::class;

    protected ?string $subheading = 'What leaves on a vehicle: party, vehicle number, bags and weight per bag. Each pass has a serial number and a verification code the gate can check by scanning it.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('New gate pass'))->icon('heroicon-o-plus')->modalHeading(__('New gate pass'))
                ->modalSubmitActionLabel(__('Issue and print'))->createAnother(false)
                ->using(function (array $data, CreateAction $action): GatePass {
                    try {
                        return app(GatePasses::class)->issue($data);
                    } catch (BusinessRuleViolation $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                        $action->halt();
                        throw $e;   // not reached: halt() stops here
                    }
                })
                ->successNotificationTitle(fn (GatePass $record) => 'Gate pass '.$record->serial.' issued'.($record->bag_count !== null ? ': '.number_format($record->bag_count).' bags' : '').($record->total_kg !== null ? ', '.number_format((float) $record->total_kg, 2).' kg' : '').'.')
                ->after(fn (GatePass $record, Component $livewire) => PrintDelivery::toPrinter($livewire, app(GatePasses::class)->pdf($record), self::fileName($record))),
            ActionGroup::make([
                ...array_map(fn (string $period, string $label) => HeaderAction::make('print_'.$period)->label(__($label))->icon('heroicon-o-printer')
                    ->action(function () use ($period): void {
                        [$from, $to] = Periods::range($period) ?? abort(404);
                        $this->printDates($from, $to);
                    }), ['today', 'yesterday', 'day_before'], ['Today', 'Yesterday', 'Day before yesterday']),
                HeaderAction::make('print_dates')->label(__('Another date…'))->icon('heroicon-o-calendar-days')
                    ->modalHeading(__('Print gate passes of a date'))->modalSubmitActionLabel(__('Print'))->modalWidth('md')
                    ->form([
                        DatePicker::make('from')->label(__('Date'))->required()->default(fn () => now('Asia/Karachi')->toDateString()),
                        DatePicker::make('to')->label(__('To (optional, for more days)'))->afterOrEqual('from'),
                    ])
                    ->action(function (array $data): void {
                        $from = CarbonImmutable::parse((string) $data['from'], 'Asia/Karachi')->startOfDay();
                        $this->printDates($from, filled($data['to'] ?? null) ? CarbonImmutable::parse((string) $data['to'], 'Asia/Karachi')->startOfDay() : $from);
                    }),
            ])->label(__('Print gate passes'))->icon('heroicon-o-printer')->color('gray')->button()
                ->visible(fn () => GatePasses::canIssue()),
        ];
    }

    /** Sends every valid pass of the dates to the printer in one go. */
    private function printDates(CarbonImmutable $from, CarbonImmutable $to): void
    {
        try {
            $print = app(GatePasses::class)->pdfOfDates($from, $to);
        } catch (BusinessRuleViolation $e) {
            Notification::make()->danger()->title(__($e->getMessage()))->send();

            return;
        }
        $dates = $from->format('d M Y').($from->equalTo($to) ? '' : ' – '.$to->format('d M Y'));
        $left = $print['cancelled'] > 0 ? __('Cancelled passes left out: :count', ['count' => $print['cancelled']]) : null;
        if ($print['pdf'] === null) {
            Notification::make()->warning()->title(__('No gate passes on :dates.', ['dates' => $dates]))->body($left)->send();

            return;
        }
        PrintDelivery::toPrinter($this, $print['pdf'], 'gate-passes-'.$from->toDateString().($from->equalTo($to) ? '' : '-to-'.$to->toDateString()).'.pdf');
        Notification::make()->success()->title(__('Printing :count gate passes of :dates.', ['count' => $print['count'], 'dates' => $dates]))->body($left)->send();
    }

    /** @return list<Action> */
    public static function rowActions(): array
    {
        return [
            Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')->color('gray')
                ->action(fn (GatePass $record, Component $livewire) => PrintDelivery::toPrinter($livewire, app(GatePasses::class)->pdf($record), self::fileName($record))),
            Action::make('pdf')->label(__('PDF'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(fn (GatePass $record) => response()->streamDownload(fn () => print app(GatePasses::class)->pdf($record), self::fileName($record))),
            WhatsAppFileButton::row('whatsapp', fn (GatePass $record) => ['party' => $record->party, 'name' => $record->party_name, 'document' => 'gate pass',
                'number' => $record->serial, 'file' => self::fileName($record), 'pdf' => fn () => app(GatePasses::class)->pdf($record)],
                fn (?GatePass $record) => $record === null || $record->cancellation === null)->label(__('WhatsApp')),
            PrintedReceiptField::row(),
            Action::make('cancel')->label(__('Cancel'))->icon('heroicon-o-x-mark')->color('danger')
                ->visible(function (GatePass $record): bool {
                    $me = Filament::auth()->user();

                    return $record->cancellation === null && $me instanceof LoginAccount && $me->hasPermission('gatepass.issue');
                })
                ->modalHeading(fn (GatePass $record) => 'Cancel gate pass '.$record->serial)
                ->modalDescription(__('The pass stays on the list marked cancelled, and the check page says it is not valid. Issue a new one if the vehicle still needs a pass.'))
                ->form([Textarea::make('reason')->label(__('Why is it cancelled?'))->required()->minLength(5)->maxLength(300)])
                ->action(function (GatePass $record, array $data): void {
                    try {
                        app(GatePasses::class)->cancel($record, (string) $data['reason']);
                    } catch (BusinessRuleViolation $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }
                    Notification::make()->success()->title('Gate pass '.$record->serial.' cancelled.')->send();
                }),
        ];
    }

    public static function fileName(GatePass $pass): string
    {
        return 'gate-pass-'.str_replace('/', '-', $pass->serial).'.pdf';
    }
}
