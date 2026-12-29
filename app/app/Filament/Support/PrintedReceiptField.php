<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Accounts\PrintedReceipts;
use App\Domain\Shared\BusinessRuleViolation;
use App\Models\Accounts\Payment;
use App\Models\Accounts\PurchaseBill;
use App\Models\Accounts\Voucher;
use App\Models\Gate\GateEvent;
use App\Models\Gate\GatePass;
use App\Models\Sales\QuickBill;
use App\Models\Sales\SalesBill;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;

/** "Printed receipt no." on forms, lists and records: the number on the paper receipt, beside the system's own number. */
final class PrintedReceiptField
{
    public const NAME = 'printed_receipt_no';

    public static function input(): TextInput
    {
        return TextInput::make(self::NAME)->label(__('Printed receipt no.'))->maxLength(PrintedReceipts::MAX)->regex(PrintedReceipts::PATTERN)
            ->helperText(__('The serial number on your printed receipt. The system\'s own number stays as it is.'));
    }

    public static function column(): TextColumn
    {
        return TextColumn::make('printedReceipt.number')->label(__('Printed receipt no.'))->placeholder('—')->fontFamily('mono')->searchable();
    }

    public static function entry(): TextEntry
    {
        return TextEntry::make('printedReceipt.number')->label(__('Printed receipt no.'))->placeholder('—');
    }

    /** @param  (Closure(Model): (Model|null))|null  $of  the record that carries the number, when it is not the page's own */
    public static function header(?Closure $of = null): Action
    {
        $of ??= fn (Model $record) => $record;

        return Action::make('printedReceipt')->label(__('Printed receipt no.'))->icon('heroicon-o-hashtag')->color('gray')
            ->visible(fn (Model $record) => self::allowed($of($record)))
            ->fillForm(fn (Model $record) => [self::NAME => ($r = $of($record)) !== null ? self::current($r) : null])
            ->form([self::input()])
            ->action(fn (Model $record, array $data) => self::save($of($record) ?? abort(404), $data[self::NAME] ?? null, true));
    }

    public static function row(): TableAction
    {
        return TableAction::make('printedReceipt')->label(__('Printed receipt no.'))->icon('heroicon-o-hashtag')->color('gray')
            ->visible(fn (Model $record) => self::allowed($record))
            ->fillForm(fn (Model $record) => [self::NAME => self::current($record)])
            ->form([self::input()])
            ->action(fn (Model $record, array $data) => self::save($record, $data[self::NAME] ?? null, true));
    }

    public static function allowed(?Model $record): bool
    {
        return self::supported($record) && PrintedReceipts::canSet($record instanceof Voucher ? $record->receiptOwner() : $record);
    }

    public static function current(Model $record): ?string
    {
        return match (true) {
            $record instanceof Voucher => $record->receiptOwner()->printedReceipt?->number,
            self::supported($record) => $record->printedReceipt?->number,
            default => null,
        };
    }

    /** Saves the number and says so when another record already has it (one paper number is normally used once). */
    public static function save(Model $record, ?string $number, bool $confirm = false): void
    {
        if (! self::supported($record) || (! $confirm && blank($number))) {
            return;
        }
        try {
            app(PrintedReceipts::class)->set($record, $number);
        } catch (BusinessRuleViolation $e) {
            Notification::make()->danger()->title(__($e->getMessage()))->persistent()->send();

            return;
        }
        if (app(PrintedReceipts::class)->isRepeated($record)) {
            Notification::make()->warning()->title(__('Printed receipt no. :number is already on another record. Please check it.', ['number' => trim((string) $number)]))->persistent()->send();
        } elseif ($confirm) {
            Notification::make()->success()->title(__('Receipt number saved'))->send();
        }
    }

    /** @phpstan-assert-if-true Payment|PurchaseBill|SalesBill|QuickBill|GatePass|GateEvent|Voucher $record */
    private static function supported(?Model $record): bool
    {
        return $record instanceof Payment || $record instanceof PurchaseBill || $record instanceof SalesBill || $record instanceof QuickBill
            || $record instanceof GatePass || $record instanceof GateEvent || $record instanceof Voucher;
    }
}
