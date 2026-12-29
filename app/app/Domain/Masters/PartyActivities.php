<?php

declare(strict_types=1);

namespace App\Domain\Masters;

use App\Domain\Saas\DataVisibility;
use App\Models\AuditLog;
use App\Models\LoginAccount;
use App\Models\Masters\Party;
use App\Support\TenantFeatureFlags;
use App\Support\Values\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything that happened with one party, newest first, like the audit log but for that party only: every audit row about
 * the party or about any record of it (saudas, vehicles, weights, bills, payments, vouchers, claims, messages …), the
 * steps of its vehicles at the gate, and every record itself, also one the audit log has no "made" row for (a quick
 * bill, say). Old records brought in from paper are records like any other. Read-only.
 */
final class PartyActivities
{
    /**
     * table => [label, party columns, number column, amount column (paise), text column, made-by column]
     *
     * @var array<string, array{0: string, 1: list<string>, 2: string|null, 3: string|null, 4: string|null, 5: string|null}>
     */
    public const RECORDS = [
        'parties' => ['Party', ['id'], 'code', null, 'name', 'created_by'],
        'party_bank_accounts' => ['Bank account', ['party_id'], null, null, 'bank_name', 'created_by'],
        'ledger_accounts' => ['Ledger account', ['party_id'], 'code', null, 'name', 'created_by'],
        'vehicles' => ['Vehicle', ['owner_party_id', 'contractor_party_id'], 'registration_no', null, null, 'created_by'],
        'drivers' => ['Driver', ['transporter_party_id'], null, null, 'name', 'created_by'],
        'quotes' => ['Quote', ['party_id', 'broker_party_id'], 'number', null, 'status', 'created_by'],
        'saudas' => ['Sauda', ['party_id', 'broker_party_id'], 'number', null, 'status', 'created_by'],
        'gate_entries' => ['Vehicle at the gate', ['party_id', 'contractor_party_id'], 'number', null, 'registration_no', 'created_by'],
        'gate_passes' => ['Gate pass', ['party_id'], 'serial', null, 'vehicle_no', 'created_by'],
        'paddy_lots' => ['Paddy lot', ['party_id'], 'number', null, null, 'created_by'],
        'paddy_stock_entries' => ['Paddy stock entry', ['party_id'], 'number', 'amount_paise', null, 'created_by'],
        'dispatch_orders' => ['Dispatch order', ['party_id'], 'number', 'estimated_value_paise', 'status', 'created_by'],
        'purchase_bills' => ['Purchase bill', ['party_id', 'broker_party_id'], 'number', 'net_paise', 'status', 'created_by'],
        'sales_bills' => ['Sales invoice', ['party_id'], 'number', 'total_paise', 'status', 'created_by'],
        'quick_bills' => ['Quick bill', ['party_id'], 'number', 'net_paise', 'kind', 'created_by'],
        'payments' => ['Payment', ['party_id'], 'number', 'amount_paise', 'mode', 'created_by'],
        'expenses' => ['Expense / income', ['party_id'], 'number', 'amount_paise', 'description', 'created_by'],
        'recurring_expenses' => ['Monthly expense', ['party_id'], null, 'amount_paise', 'name', 'created_by'],
        'claims' => ['Claim', ['party_id', 'transporter_party_id'], 'number', 'claimed_paise', 'type', 'created_by'],
        'contractor_rates' => ['Contractor rate', ['party_id'], 'code', 'rate_paise', 'work', 'created_by'],
        'contractor_bills' => ['Contractor bill', ['party_id'], 'number', 'payable_paise', 'status', 'prepared_by'],
        'paper_records' => ['Old record (from paper)', ['party_id'], 'paper_number', 'amount_paise', 'kind', 'entered_by'],
        'bank_email_transactions' => ['Bank message', ['party_id'], 'number', 'amount_paise', 'bank_name', null],
        'party_messages' => ['Message to the party', ['party_id'], null, null, 'event', 'created_by'],
        'statement_shares' => ['Statement sent', ['party_id'], null, null, 'channel', 'created_by'],
    ];

    /**
     * Records found through another one of the party's.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string|null, 4: string|null, 5: string|null, 6: string}> table => [label, parent table, column with the parent's id, number, amount, text, made-by]
     */
    private const CHILDREN = [
        'weighments' => ['Weight', 'gate_entries', 'gate_entry_id', null, null, 'kind', 'created_by'],
        'lab_tests' => ['Lab test', 'gate_entries', 'gate_entry_id', 'sample_code', null, null, 'created_by'],
        'gate_price_versions' => ['Price negotiation', 'gate_entries', 'gate_entry_id', null, 'price_paise_per_maund', 'status', 'proposed_by'],
        'quick_bill_payments' => ['Money on a quick bill', 'quick_bills', 'quick_bill_id', 'reference', 'amount_paise', 'mode', 'created_by'],
        'contractor_bill_payments' => ['Contractor bill paid', 'contractor_bills', 'contractor_bill_id', 'reference', 'amount_paise', 'mode', 'created_by'],
    ];

    /** Audit actions that already say a record was made (beside the usual "….created"). */
    private const MADE = ['voucher.posted', 'gate_pass.issued', 'paper_record.entered'];

    /** @return array<string, string> table => label, for the filter */
    public static function kinds(): array
    {
        $kinds = array_map(fn (array $r) => $r[0], self::RECORDS + self::CHILDREN) + ['vouchers' => 'Voucher', 'gate_events' => 'Step at the gate'];
        if (TenantFeatureFlags::hidesLabTests()) {
            unset($kinds['lab_tests']);
        }

        return $kinds;
    }

    /**
     * One page of the party's activities.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function page(Party $party, ?CarbonImmutable $from, ?CarbonImmutable $to, string $kind = '', string $search = '', int $perPage = 50, int $page = 1): LengthAwarePaginator
    {
        $query = $this->query($party, $kind);
        $from = CarbonImmutable::instance(DataVisibility::clampDate($from ?? CarbonImmutable::parse('2000-01-01', 'Asia/Karachi'), 'accounts'));
        $query->where('at', '>=', $from->startOfDay()->utc()->toDateTimeString());
        if ($to !== null) {
            $query->where('at', '<', $to->addDay()->startOfDay()->utc()->toDateTimeString());
        }
        $term = mb_strtolower(trim($search));
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->whereRaw('LOWER(ref) LIKE ?', [$like])->orWhereRaw('LOWER(action) LIKE ?', [$like])->orWhereRaw('LOWER(info) LIKE ?', [$like]));
        }
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('at')->orderByDesc('id')->forPage($page, $perPage)->get();

        return new LengthAwarePaginator($this->present($rows->all()), $total, $perPage, $page);
    }

    private function query(Party $party, string $kind): Builder
    {
        $parts = [];
        foreach (self::RECORDS as $table => [, $columns, $ref, $amount, $text, $by]) {
            $mine = fn (Builder $q) => $q->where('r.entity_id', $party->entity_id)->where(function (Builder $w) use ($columns, $party): void {
                foreach ($columns as $c) {
                    $w->orWhere("r.{$c}", $party->id);
                }
            });
            array_push($parts, ...$this->both($table, $mine, $ref, $amount, $text, $by, $kind));
        }
        $noLab = TenantFeatureFlags::hidesLabTests($party->entity_id);
        foreach (self::CHILDREN as $table => [, $parent, $key, $ref, $amount, $text, $by]) {
            if ($noLab && $table === 'lab_tests') {
                continue;
            }
            $mine = fn (Builder $q) => $q->where('r.entity_id', $party->entity_id)->whereIn("r.{$key}", $this->idsOf($parent, $party));
            array_push($parts, ...$this->both($table, $mine, $ref, $amount, $text, $by, $kind));
        }
        // Every voucher that touches the party's account.
        $mine = fn (Builder $q) => $q->where('r.entity_id', $party->entity_id)->whereIn('r.id', DB::table('voucher_lines')
            ->whereIn('ledger_account_id', $this->idsOf('ledger_accounts', $party))->select('voucher_id'));
        array_push($parts, ...$this->both('vouchers', $mine, 'number', 'total_paise', 'narration', 'created_by', $kind));
        // The steps of its vehicles at the gate.
        if ($kind === '' || $kind === 'gate_events') {
            $parts[] = DB::table('gate_events as r')->join('gate_entries as g', 'g.id', '=', 'r.gate_entry_id')->where('r.entity_id', $party->entity_id)
                ->whereIn('r.gate_entry_id', $this->idsOf('gate_entries', $party))
                ->when($noLab, fn (Builder $q) => $q->where('r.event', 'not like', 'lab%'))
                ->selectRaw("'step' AS source, ".self::text('r.id').' AS id, r.occurred_at AS at, '.self::text('r.event').' AS action, \'gate_events\' AS kind, '
                    .self::text('r.gate_entry_id').' AS subject_id, '.self::text('g.number').' AS ref, '.self::NO_AMOUNT.' AS amount, '
                    .self::text('g.registration_no').' AS info, '.self::text('r.actor_login_account_id').' AS actor');
        }
        $union = array_shift($parts);
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        return DB::query()->fromSub($union, 'activity');
    }

    private const NO_AMOUNT = 'CAST(NULL AS decimal(20,0))';

    /**
     * The audit rows about a table's records of this party, and the records the audit log has no "made" row for.
     *
     * @param  callable(Builder): Builder  $mine  narrows a query on the table (alias r) to the party's records
     * @return list<Builder>
     */
    private function both(string $table, callable $mine, ?string $ref, ?string $amount, ?string $text, ?string $by, string $kind): array
    {
        if ($kind !== '' && $kind !== $table) {
            return [];
        }
        $column = fn (?string $c) => $c === null ? self::text('NULL') : self::text("r.{$c}");
        $facts = $column($ref).' AS ref, '.($amount === null ? self::NO_AMOUNT : "CAST(r.{$amount} AS decimal(20,0))").' AS amount, '.$column($text).' AS info, ';
        $id = self::text('r.id');

        $audit = $mine(DB::table('audit_log as a')->join("{$table} as r", fn ($j) => $j->whereRaw("a.subject_id = {$id}"))->where('a.subject_type', $table))
            ->when(TenantFeatureFlags::hidesWeightScale(), fn (Builder $q) => $q->where('a.action', '<>', 'weighment.checked'))
            ->selectRaw("'audit' AS source, ".self::text('a.id').' AS id, a.occurred_at AS at, '.self::text('a.action')." AS action, '{$table}' AS kind, {$id} AS subject_id, "
                .$facts.self::text('a.actor_login_account_id').' AS actor');
        $record = $mine(DB::table("{$table} as r"))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('audit_log as a')->where('a.subject_type', $table)->whereRaw("a.subject_id = {$id}")
                ->where(fn (Builder $w) => $w->where('a.action', 'like', '%.created')->orWhereIn('a.action', self::MADE)))
            ->selectRaw("'record' AS source, {$id} AS id, r.created_at AS at, ".self::text("'made'")." AS action, '{$table}' AS kind, {$id} AS subject_id, ".$facts.$column($by).' AS actor');

        return [$audit, $record];
    }

    /** The ids of the party's records in one of the RECORDS tables. */
    private function idsOf(string $table, Party $party): Builder
    {
        return DB::table($table)->where('entity_id', $party->entity_id)->where(function (Builder $w) use ($table, $party): void {
            foreach (self::RECORDS[$table][1] as $c) {
                $w->orWhere($c, $party->id);
            }
        })->select('id');
    }

    /** A value as text, on PostgreSQL and MariaDB. */
    private static function text(string $value): string
    {
        return DB::getDriverName() === 'pgsql' ? "CAST({$value} AS varchar)" : "CAST({$value} AS CHAR)";
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $rows): array
    {
        $labels = self::kinds();
        $audits = AuditLog::query()->whereIn('id', array_column(array_filter($rows, fn ($r) => $r->source === 'audit'), 'id'))->get()->keyBy('id');
        $who = LoginAccount::query()->whereIn('id', array_values(array_unique(array_filter(array_column($rows, 'actor')))))->pluck('username', 'id');

        return array_map(function (object $r) use ($labels, $audits, $who): array {
            $audit = $audits->get($r->id);

            return [
                'id' => $r->id, 'at' => CarbonImmutable::parse($r->at, 'UTC')->timezone('Asia/Karachi'), 'kind' => $r->kind, 'label' => $labels[$r->kind] ?? $r->kind,
                'action' => self::actionLabel((string) $r->action), 'subject_id' => $r->subject_id, 'ref' => $r->ref,
                'amount' => $r->amount === null ? null : Money::paise(abs((int) $r->amount))->format(),
                'info' => $r->info === null ? null : Str::limit(str_replace('_', ' ', (string) $r->info), 160),
                'who' => $r->actor === null ? null : ($who[$r->actor] ?? null),
                'changes' => $audit === null ? [] : self::changes($audit),
            ];
        }, $rows);
    }

    /** "purchase_bill.updated" → "Updated", "voucher.posted" → "Posted". */
    private static function actionLabel(string $action): string
    {
        return Str::ucfirst(str_replace('_', ' ', Str::afterLast($action, '.')));
    }

    /**
     * What the audit row recorded: [field, old, new]. Values that are empty before and after are left out.
     *
     * @return list<array{0: string, 1: string|null, 2: string|null}>
     */
    private static function changes(AuditLog $audit): array
    {
        $text = fn (mixed $v): ?string => match (true) {
            $v === null || $v === '' || $v === [] => null,
            is_bool($v) => $v ? 'yes' : 'no',
            is_scalar($v) => Str::limit((string) $v, 200),
            default => Str::limit((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200),
        };
        $old = (array) $audit->old_values;
        $new = (array) $audit->new_values + (array) $audit->meta;
        $out = [];
        foreach (array_unique([...array_keys($new), ...array_keys($old)]) as $key) {
            if (in_array($key, ['id', 'entity_id', 'created_by'], true)) {
                continue;
            }
            $pair = [$text($old[$key] ?? null), $text($new[$key] ?? null)];
            if (str_contains((string) $key, 'paise')) {   // kept in paisa
                $pair = array_map(fn (?string $v) => $v !== null && preg_match('/^-?\d+$/', $v) === 1 ? Money::paise((int) $v)->format() : $v, $pair);
            }
            if ($pair !== [null, null]) {
                $out[] = [Str::ucfirst(str_replace(['_paise', '_'], ['', ' '], (string) $key)), ...$pair];
            }
        }

        return $out;
    }
}
