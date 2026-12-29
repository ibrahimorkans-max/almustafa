<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\ActorContext;
use App\Domain\Gate\GatePasses;
use App\Domain\Sales\QuickBills;
use App\Domain\Shared\BusinessRuleViolation;
use App\Models\Accounts\PaperRecord;
use App\Models\Accounts\Payment;
use App\Models\Accounts\PrintedReceipt;
use App\Models\Accounts\PurchaseBill;
use App\Models\Accounts\Voucher;
use App\Models\Gate\GateEvent;
use App\Models\Gate\GatePass;
use App\Models\Sales\QuickBill;
use App\Models\Sales\SalesBill;
use Illuminate\Support\Facades\DB;

/**
 * The serial number of the printed (paper) receipt of a payment, bill, gate pass or voucher. The system's own number
 * stays as it is; this one can be typed, corrected or removed at any time, also once the record is posted, and every
 * change is in the audit log.
 */
final class PrintedReceipts
{
    public const MAX = 40;

    public const PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} .\/#-]*$/u';

    public function __construct(private readonly ActorContext $actor, private readonly AuditLogger $audit) {}

    public static function canSet(Payment|PurchaseBill|SalesBill|QuickBill|GatePass|GateEvent|Voucher $record): bool
    {
        $me = app(ActorContext::class)->account();

        return $me !== null && match (true) {
            $record instanceof GatePass => GatePasses::canIssue(),
            // Of a vehicle's steps only the gate pass of a sales dispatch has a receipt.
            $record instanceof GateEvent => $record->event === 'gate_pass_issued' && $me->hasPermission('gatepass.issue'),
            $record instanceof QuickBill => QuickBills::canCreate(),
            $record instanceof Payment => $me->hasPermission('payment.create'),
            default => $me->hasPermission('ledger.post'),
        };
    }

    /** Sets the number, or removes it when empty. A voucher made for a bill or payment shares that record's number. */
    public function set(Payment|PurchaseBill|SalesBill|QuickBill|GatePass|GateEvent|Voucher $record, ?string $number): void
    {
        $record = $record instanceof Voucher ? $record->receiptOwner() : $record;
        if (! self::canSet($record)) {
            throw new BusinessRuleViolation('You do not have the right to write the receipt number of this record.');
        }
        $number = trim((string) $number);
        if ($number !== '' && (mb_strlen($number) > self::MAX || preg_match(self::PATTERN, $number) !== 1)) {
            throw new BusinessRuleViolation('The printed receipt number may have up to 40 letters, digits, spaces and - / . #');
        }
        DB::transaction(function () use ($record, $number): void {
            $row = PrintedReceipt::query()->where('subject_type', $record->getTable())->where('subject_id', $record->id)->lockForUpdate()->first();
            $old = $row?->number;
            if ((string) $old === $number) {
                return;
            }
            if ($number === '') {
                $row?->delete();
            } elseif ($row !== null) {
                $row->update(['number' => $number]);
            } else {
                PrintedReceipt::query()->create(['entity_id' => $record->entity_id, 'subject_type' => $record->getTable(), 'subject_id' => $record->id,
                    'number' => $number, 'created_by' => $this->actor->accountId()]);
            }
            $this->audit->record('receipt.printed_number', $record, ['printed_receipt_no' => $old], ['printed_receipt_no' => $number === '' ? null : $number]);
        });
        $record->unsetRelation('printedReceipt');
    }

    /** Whether another record of the same kind already has this record's receipt number (allowed, but worth a look). */
    public function isRepeated(Payment|PurchaseBill|SalesBill|QuickBill|GatePass|GateEvent|Voucher $record): bool
    {
        $record = $record instanceof Voucher ? $record->receiptOwner() : $record;
        $number = $record->printedReceipt?->number;

        return $number !== null && PrintedReceipt::query()->where('entity_id', $record->entity_id)->where('subject_type', $record->getTable())
            ->where('number', $number)->where('subject_id', '<>', $record->id)->exists();
    }

    /**
     * For account statements: the printed number of each voucher (its bill's or payment's, or the number on the paper
     * of an old record).
     *
     * @param  list<string>  $numbers  voucher numbers
     * @return array<string, string>
     */
    public function forVouchers(array $numbers): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($numbers)), 1000) as $chunk) {
            $vouchers = Voucher::query()->whereIn('number', $chunk)->with(Voucher::RECEIPT_RELATIONS)->get();
            $papers = PaperRecord::query()->whereIn('id', $vouchers->where('source_type', PaperRecords::SOURCE)->pluck('source_id')->filter())->pluck('paper_number', 'id');
            foreach ($vouchers as $v) {
                $number = $v->receiptOwner()->printedReceipt?->number ?? $papers[$v->source_id ?? ''] ?? null;
                if (filled($number)) {
                    $out[$v->number] = (string) $number;
                }
            }
        }

        return $out;
    }
}
