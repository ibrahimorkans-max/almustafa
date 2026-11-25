<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Accounts\StockValuation;
use App\Domain\Approvals\SelfApproval;
use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\ActorContext;
use App\Domain\Documents\DocumentNumbers;
use App\Domain\Inventory\StockLedger;
use App\Domain\Shared\BusinessRuleViolation;
use App\Models\Inventory\PaddyLot;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionBatchCost;
use App\Models\Production\ProductionBatchLine;
use App\Models\Production\ProductionLog;
use App\Support\Values\Weight;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Production batches with approval and posting (workflow "staged"):
 *
 *   draft → pending approval → approved → in progress → completed → posted → (reversed)
 *                         ↘ rejected                  (cancelled at any point before posting)
 *
 * The operator plans the batch and enters its lines: paddy consumed (from which godown, optionally which
 * lot), every product that came off the line (any number, each into its godown) and moisture lost in
 * drying. Lines move no stock, so a draft or unapproved batch never changes inventory. An approver posts
 * the completed batch: in one database transaction the paddy is consumed and every output is added (the
 * stock ledger refuses more paddy than the godown holds, and then nothing is posted), the yield is frozen
 * and the outputs are valued. A posted batch cannot be posted again or edited; it is undone only by a
 * reversal that a second person approves, which books opposite ledger rows and keeps the originals.
 *
 * Rights: production.log to plan, enter, start, complete and ask for a reversal; production.approve to
 * approve, post and approve a reversal (never one's own).
 */
final class BatchWorkflow
{
    private const KG = '/^\d{1,12}(\.\d{1,3})?$/';

    public function __construct(
        private readonly ProductionService $production,
        private readonly StockLedger $stock,
        private readonly DocumentNumbers $numbers,
        private readonly ActorContext $actor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  paddy_product_id, source_godown_id, floor_godown_id, planned_kg, opened_at, line, shift, machine,
     *                                      operator_login_account_id, supervisor_login_account_id, moisture_percent, notes
     */
    public function plan(array $data, bool $submit = false): ProductionBatch
    {
        $this->require('production.log');

        return DB::transaction(function () use ($data, $submit): ProductionBatch {
            $values = $this->validatePlan($data);
            $openedAt = $values['opened_at'];
            $batch = new ProductionBatch($values + ['workflow' => ProductionBatch::STAGED]);
            $batch->status = ProductionBatch::DRAFT;
            $batch->number = $this->numbers->next(DocumentNumbers::BATCH, $openedAt);
            $batch->save();
            $this->audit->record('production_batch.planned', $batch, null, ['number' => $batch->number, 'planned_kg' => $batch->planned_kg]);

            return $submit ? $this->submit($batch) : $batch;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function updatePlan(ProductionBatch $batch, array $data): ProductionBatch
    {
        $this->require('production.log');

        return DB::transaction(function () use ($batch, $data): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::DRAFT);
            $batch->fill($this->validatePlan($data))->save();

            return $batch;
        });
    }

    public function submit(ProductionBatch $batch): ProductionBatch
    {
        $this->require('production.log');

        return $this->move($batch, [ProductionBatch::DRAFT], ProductionBatch::PENDING, ['submitted_at' => now()], 'submitted');
    }

    public function approve(ProductionBatch $batch, ?string $note = null): ProductionBatch
    {
        $this->require('production.approve');

        return DB::transaction(function () use ($batch, $note): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::PENDING);
            $this->assertNotOwn($batch->created_by, 'You cannot approve your own production batch.');

            return $this->move($batch, [ProductionBatch::PENDING], ProductionBatch::APPROVED,
                ['approved_by' => $this->actor->accountId(), 'approved_at' => now(), 'decision_note' => self::text($note)], 'approved');
        });
    }

    public function reject(ProductionBatch $batch, string $note): ProductionBatch
    {
        $this->require('production.approve');
        self::reason($note);

        return DB::transaction(function () use ($batch, $note): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::PENDING);
            $this->assertNotOwn($batch->created_by, 'You cannot decide your own production batch.');

            return $this->move($batch, [ProductionBatch::PENDING], ProductionBatch::REJECTED,
                ['approved_by' => $this->actor->accountId(), 'approved_at' => now(), 'decision_note' => trim($note)], 'rejected');
        });
    }

    public function start(ProductionBatch $batch, ?CarbonInterface $at = null): ProductionBatch
    {
        $this->require('production.log');

        return $this->move($batch, [ProductionBatch::APPROVED], ProductionBatch::IN_PROGRESS, ['started_at' => $at ?? now()], 'started');
    }

    /** Production is over: inputs and outputs are in, waiting to be posted. */
    public function complete(ProductionBatch $batch, ?CarbonInterface $at = null): ProductionBatch
    {
        $this->require('production.log');

        return DB::transaction(function () use ($batch, $at): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::IN_PROGRESS);
            $lines = $batch->lines()->get();
            if (! $lines->contains('kind', ProductionBatchLine::INPUT)) {
                throw new BusinessRuleViolation('Enter the paddy consumed before completing the batch.');
            }
            if (! $lines->contains('kind', ProductionBatchLine::OUTPUT)) {
                throw new BusinessRuleViolation('Enter what came off the line before completing the batch.');
            }

            return $this->move($batch, [ProductionBatch::IN_PROGRESS], ProductionBatch::COMPLETED,
                ['completed_at' => now(), 'ended_at' => $at ?? $batch->ended_at ?? now()], 'completed');
        });
    }

    /** Back to "in progress" to correct the lines before posting. */
    public function reopen(ProductionBatch $batch): ProductionBatch
    {
        $this->require('production.log');

        return $this->move($batch, [ProductionBatch::COMPLETED], ProductionBatch::IN_PROGRESS, ['completed_at' => null], 'reopened');
    }

    public function cancel(ProductionBatch $batch, string $note): ProductionBatch
    {
        self::reason($note);

        return DB::transaction(function () use ($batch, $note): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::DRAFT, ProductionBatch::PENDING, ProductionBatch::APPROVED, ProductionBatch::IN_PROGRESS, ProductionBatch::COMPLETED);
            if ($batch->created_by !== $this->actor->accountId() && ! $this->can('production.approve')) {
                throw new BusinessRuleViolation('Only the person who planned the batch or an approver can cancel it.');
            }

            return $this->move($batch, [$batch->status], ProductionBatch::CANCELLED, ['decision_note' => trim($note)], 'cancelled');
        });
    }

    /**
     * Replaces the lines of one kind (the dynamic rows of the entry screen) in one go.
     *
     * @param  list<array<string, mixed>>  $rows  product_id, godown_id, lot_id, quantity_kg, grade, quality_remarks, note
     */
    public function setLines(ProductionBatch $batch, string $kind, array $rows): ProductionBatch
    {
        $this->require('production.log');
        if (! in_array($kind, [ProductionBatchLine::INPUT, ProductionBatchLine::OUTPUT, ProductionBatchLine::MOISTURE_LOSS], true)) {
            throw new BusinessRuleViolation('Unknown kind of line.');
        }

        return DB::transaction(function () use ($batch, $kind, $rows): ProductionBatch {
            $batch = $this->lock($batch, ...ProductionBatch::ENTRY_STATES);
            $clean = [];
            $seen = [];
            foreach ($rows as $row) {
                if (! filled($row['quantity_kg'] ?? null) && ! filled($row['product_id'] ?? null)) {
                    continue; // an empty row left on the screen
                }
                $line = $this->validateLine($batch, $kind, $row);
                $key = ($line['product_id'] ?? '').'|'.($line['godown_id'] ?? '').'|'.($line['lot_id'] ?? '');
                if ($kind !== ProductionBatchLine::MOISTURE_LOSS && isset($seen[$key])) {
                    throw new BusinessRuleViolation('The same product, godown and lot is entered twice; put it on one row.');
                }
                $seen[$key] = true;
                $clean[] = $line;
            }
            ProductionBatchLine::query()->where('batch_id', $batch->id)->where('kind', $kind)->delete();
            foreach ($clean as $line) {
                ProductionBatchLine::query()->create($line + ['batch_id' => $batch->id, 'kind' => $kind]);
            }
            $this->audit->record('production_batch.lines', $batch, null, ['kind' => $kind, 'rows' => count($clean)]);

            return $batch->refresh();
        });
    }

    /** Batch costs other than the paddy (labour, electricity …); until posting. */
    public function setCosts(ProductionBatch $batch, array $rows): ProductionBatch
    {
        if (! $this->can('production.log') && ! $this->can('production.approve')) {
            throw new BusinessRuleViolation("You need 'production.log' for this.");
        }

        return DB::transaction(function () use ($batch, $rows): ProductionBatch {
            $batch = $this->lock($batch, ...[...ProductionBatch::ENTRY_STATES, ProductionBatch::COMPLETED, ProductionBatch::PENDING]);
            ProductionBatchCost::query()->where('batch_id', $batch->id)->delete();
            foreach ($rows as $row) {
                if (! filled($row['amount_paise'] ?? null)) {
                    continue;
                }
                $kind = (string) ($row['kind'] ?? '');
                $amount = (int) $row['amount_paise'];
                if (! isset(ProductionBatchCost::KINDS[$kind]) || $amount <= 0) {
                    throw new BusinessRuleViolation('Each cost needs its kind and an amount above zero.');
                }
                ProductionBatchCost::query()->create(['batch_id' => $batch->id, 'kind' => $kind, 'amount_paise' => $amount, 'note' => self::text($row['note'] ?? null)]);
            }

            return $batch->refresh();
        });
    }

    /**
     * Posts a completed batch to stock in one transaction. A process loss above the limit needs a reason.
     */
    public function post(ProductionBatch $batch, ?string $lossNote = null): ProductionBatch
    {
        $this->require('production.approve');

        return DB::transaction(function () use ($batch, $lossNote): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::COMPLETED);
            $this->assertNotOwn($batch->created_by, 'You cannot post your own production batch; another approver must.');
            $lines = $batch->lines()->with('product', 'godown')->get();
            $summary = $this->summary($batch, $lines);
            $limit = (int) config('ricemill.inventory.unaccounted_loss_bp');
            if ($summary['recovery']['process_loss_bp'] > $limit && mb_strlen(trim((string) $lossNote)) < 5) {
                throw new BusinessRuleViolation(sprintf('The process loss is %s %% (%s kg), above the limit of %s %%. Check the weights, or give the reason it is accepted.',
                    $summary['recovery']['process_loss_pct'], $summary['recovery']['process_loss_kg'], number_format($limit / 100, 2)));
            }
            if (bccomp($summary['recovery']['process_loss_kg'], '0', 3) < 0) {
                throw new BusinessRuleViolation(sprintf('More was weighed out (%s kg with moisture) than paddy went in (%s kg). Correct the lines first.',
                    $summary['recovery']['accounted_kg'], $summary['recovery']['input_kg']));
            }

            $start = $batch->started_at ?? $batch->opened_at;
            $end = $batch->ended_at && $batch->ended_at->greaterThan($start) ? $batch->ended_at : $start->copy()->addMinute();
            if ($end->greaterThan(now())) {
                $end = now();
                $start = $start->greaterThanOrEqualTo($end) ? $end->copy()->subMinute() : $start;
            }
            $untracked = [];
            foreach ($lines->sortBy(fn (ProductionBatchLine $l) => $l->kind === ProductionBatchLine::INPUT ? 0 : 1) as $line) {
                if ($line->kind === ProductionBatchLine::MOISTURE_LOSS) {
                    continue;
                }
                if ($line->kind === ProductionBatchLine::OUTPUT && (! $line->product->is_stock_item || $line->godown === null)) {
                    // Weighed waste that the mill does not keep in stock: counted in the yield, no stock.
                    $untracked[$line->product_id] = bcadd($untracked[$line->product_id] ?? '0', (string) $line->quantity_kg, 3);

                    continue;
                }
                $this->production->bookStaged($batch, $line->kind === ProductionBatchLine::INPUT ? ProductionLog::INPUT : ProductionLog::OUTPUT,
                    $line->product, $line->godown, (string) $line->quantity_kg, $start, $end, $line->note, $line->lot_id);
            }
            $batch->refresh(); // the logs above saved the batch's totals
            $this->production->freeze($batch, [
                'moisture_kg' => $summary['recovery']['moisture_kg'],
                'recovery' => $summary['recovery'],
                'paddy_avg_paise_per_kg' => app(StockValuation::class)->averageOf($batch->paddy_product_id),
            ], $untracked);
            $batch->forceFill(['status' => ProductionBatch::POSTED, 'posted_by' => $this->actor->accountId(), 'posted_at' => now(),
                'loss_note' => filled($lossNote) ? trim((string) $lossNote) : null])->save();
            $this->audit->record('production_batch.posted', $batch, null, [
                'number' => $batch->number, 'input_kg' => $summary['recovery']['input_kg'], 'output_kg' => $summary['recovery']['output_kg'],
                'process_loss_kg' => $summary['recovery']['process_loss_kg'],
            ], array_filter(['loss_note' => $batch->loss_note]));

            return $batch->refresh();
        });
    }

    public function requestReversal(ProductionBatch $batch, string $reason): ProductionBatch
    {
        if (! $this->can('production.log') && ! $this->can('production.approve')) {
            throw new BusinessRuleViolation("You need 'production.log' for this.");
        }
        self::reason($reason);

        return DB::transaction(function () use ($batch, $reason): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::POSTED);
            if ($batch->reversal_requested_at !== null) {
                throw new BusinessRuleViolation('A reversal of this batch is already waiting for approval.');
            }
            $batch->forceFill(['reversal_requested_by' => $this->actor->accountId(), 'reversal_requested_at' => now(), 'reversal_reason' => trim($reason)])->save();
            $this->audit->record('production_batch.reversal_requested', $batch, null, ['number' => $batch->number], ['reason' => trim($reason)]);

            return $batch;
        });
    }

    public function withdrawReversal(ProductionBatch $batch): ProductionBatch
    {
        return DB::transaction(function () use ($batch): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::POSTED);
            if ($batch->reversal_requested_by !== $this->actor->accountId() && ! $this->can('production.approve')) {
                throw new BusinessRuleViolation('Only the person who asked or an approver can withdraw the reversal.');
            }
            $batch->forceFill(['reversal_requested_by' => null, 'reversal_requested_at' => null, 'reversal_reason' => null])->save();

            return $batch;
        });
    }

    /**
     * Approves a requested reversal (not one's own): opposite stock ledger rows for every log, outputs first,
     * so a product no longer in its godown stops the reversal and nothing changes. The originals stay.
     */
    public function approveReversal(ProductionBatch $batch): ProductionBatch
    {
        $this->require('production.approve');

        return DB::transaction(function () use ($batch): ProductionBatch {
            $batch = $this->lock($batch, ProductionBatch::POSTED);
            if ($batch->reversal_requested_at === null) {
                throw new BusinessRuleViolation('No reversal was asked for this batch.');
            }
            $this->assertNotOwn($batch->reversal_requested_by, 'You cannot approve a reversal you asked for.');
            try {
                $this->production->reverseAll($batch, 'Batch reversed: '.$batch->reversal_reason);
            } catch (BusinessRuleViolation $e) {
                throw new BusinessRuleViolation('The batch cannot be reversed: '.$e->getMessage().' Its outputs must still be in their godowns.');
            }
            $batch->forceFill(['status' => ProductionBatch::REVERSED, 'reversed_by' => $this->actor->accountId(), 'reversed_at' => now()])->save();
            $this->audit->record('production_batch.reversed', $batch, null, ['number' => $batch->number], ['reason' => $batch->reversal_reason]);

            return $batch;
        });
    }

    /**
     * The weight account of a staged batch from its lines (before posting) or its frozen yield (after).
     *
     * @return array{recovery: array<string, mixed>, rows: list<array{product: string, category: string, kg: string, pct: string}>, inputs: list<array{product: string, godown: string, lot: string|null, kg: string}>}
     */
    public function summary(ProductionBatch $batch, ?Collection $lines = null): array
    {
        $lines ??= $batch->lines()->with('product', 'godown', 'lot')->get();
        $input = '0';
        $moisture = '0';
        $outputs = [];
        $categories = [];
        $names = [];
        $inputs = [];
        foreach ($lines as $line) {
            $kg = (string) $line->quantity_kg;
            match ($line->kind) {
                ProductionBatchLine::INPUT => $input = bcadd($input, $kg, 3),
                ProductionBatchLine::MOISTURE_LOSS => $moisture = bcadd($moisture, $kg, 3),
                default => $outputs[$line->product_id] = bcadd($outputs[$line->product_id] ?? '0', $kg, 3),
            };
            if ($line->kind === ProductionBatchLine::INPUT) {
                $inputs[] = ['product' => (string) $line->product?->name, 'godown' => (string) $line->godown?->name, 'lot' => $line->lot?->number, 'kg' => $kg];
            }
            if ($line->product !== null) {
                $categories[$line->product_id] = $line->product->category;
                $names[$line->product_id] = $line->product->name;
            }
        }
        $recovery = Recovery::of($input, $outputs, $categories, $moisture);
        $rows = [];
        foreach ($outputs as $productId => $kg) {
            $rows[] = ['product' => (string) ($names[$productId] ?? ''), 'category' => (string) ($categories[$productId] ?? ''), 'kg' => $kg, 'pct' => Recovery::pct($kg, $input)];
        }

        return ['recovery' => $recovery, 'rows' => $rows, 'inputs' => $inputs];
    }

    /** Paddy in the batch's source godown (or floor) the person can still use, for the screen. */
    public function availablePaddy(ProductionBatch $batch, Godown $godown): string
    {
        return $this->stock->balance($batch->paddy, $godown)->kg;
    }

    // ------------------------------------------------------------------ internals

    /** @param  array<string, mixed>  $data */
    private function validatePlan(array $data): array
    {
        $paddy = Product::query()->find($data['paddy_product_id'] ?? null);
        if ($paddy === null || $paddy->category !== 'paddy' || $paddy->status !== 'active') {
            throw new BusinessRuleViolation('Choose the paddy to mill.');
        }
        $source = Godown::query()->find($data['source_godown_id'] ?? null);
        if ($source === null || $source->status !== 'active' || $source->is_system) {
            throw new BusinessRuleViolation('Choose the godown the paddy comes from.');
        }
        $floor = filled($data['floor_godown_id'] ?? null) ? Godown::query()->find($data['floor_godown_id']) : null;
        if (filled($data['floor_godown_id'] ?? null) && ($floor === null || $floor->status !== 'active' || $floor->is_system)) {
            throw new BusinessRuleViolation('Choose an active production floor.');
        }
        $planned = trim((string) ($data['planned_kg'] ?? ''));
        if (! preg_match(self::KG, $planned) || bccomp($planned, '0', 3) <= 0) {
            throw new BusinessRuleViolation('Enter the planned paddy quantity in kg.');
        }
        $moisture = filled($data['moisture_percent'] ?? null) ? (string) $data['moisture_percent'] : null;
        if ($moisture !== null && (! is_numeric($moisture) || (float) $moisture < 0 || (float) $moisture > 60)) {
            throw new BusinessRuleViolation('Moisture is a percentage between 0 and 60.');
        }
        foreach (['operator_login_account_id', 'supervisor_login_account_id'] as $field) {
            if (filled($data[$field] ?? null)) {
                $who = LoginAccount::query()->find($data[$field]);
                if ($who === null || ! $who->isActive()) {
                    throw new BusinessRuleViolation('The operator and supervisor must be active users.');
                }
            }
        }
        $openedAt = isset($data['opened_at']) && filled($data['opened_at']) ? CarbonImmutable::parse((string) $data['opened_at']) : CarbonImmutable::now();

        return [
            'paddy_product_id' => $paddy->id, 'source_godown_id' => $source->id, 'floor_godown_id' => $floor?->id,
            'planned_kg' => Weight::kg($planned)->kg, 'opened_at' => $openedAt,
            'line' => self::text($data['line'] ?? null, 60), 'shift' => self::text($data['shift'] ?? null, 30), 'machine' => self::text($data['machine'] ?? null, 60),
            'operator_login_account_id' => filled($data['operator_login_account_id'] ?? null) ? $data['operator_login_account_id'] : null,
            'supervisor_login_account_id' => filled($data['supervisor_login_account_id'] ?? null) ? $data['supervisor_login_account_id'] : null,
            'moisture_percent' => $moisture, 'notes' => self::text($data['notes'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function validateLine(ProductionBatch $batch, string $kind, array $row): array
    {
        $kg = trim((string) ($row['quantity_kg'] ?? ''));
        if (! preg_match(self::KG, $kg) || bccomp($kg, '0', 3) <= 0) {
            throw new BusinessRuleViolation('Every row needs a quantity in kg above zero.');
        }
        if ($kind === ProductionBatchLine::MOISTURE_LOSS) {
            return ['product_id' => null, 'godown_id' => null, 'lot_id' => null, 'quantity_kg' => Weight::kg($kg)->kg, 'note' => self::text($row['note'] ?? null)];
        }
        $product = Product::query()->find($row['product_id'] ?? null) ?? throw new BusinessRuleViolation('Every row needs its product.');
        $godown = filled($row['godown_id'] ?? null) ? Godown::query()->find($row['godown_id']) : null;
        if ($kind === ProductionBatchLine::INPUT) {
            if ($product->id !== $batch->paddy_product_id) {
                throw new BusinessRuleViolation("This batch mills {$batch->paddy->name}, not {$product->name}.");
            }
            if ($godown === null) {
                throw new BusinessRuleViolation('Choose the godown (or production floor) the paddy is taken from.');
            }
            $lotId = filled($row['lot_id'] ?? null) ? (string) $row['lot_id'] : null;
            if ($lotId !== null && PaddyLot::query()->whereKey($lotId)->value('product_id') !== $product->id) {
                throw new BusinessRuleViolation('The lot chosen is not this paddy.');
            }
        } else {
            $lotId = null;
            if (! in_array($product->category, Product::OUTPUT_CATEGORIES, true)) {
                throw new BusinessRuleViolation("{$product->name} is not rice or a by-product (or waste).");
            }
            if ($product->is_stock_item && $godown === null) {
                $godown = $product->default_godown_id ? Godown::query()->find($product->default_godown_id) : null;
                if ($godown === null) {
                    throw new BusinessRuleViolation("Choose the godown {$product->name} goes into.");
                }
            }
            if ($godown !== null && $product->default_godown_id !== null && $godown->id !== $product->default_godown_id && ! $this->can('production.approve')) {
                throw new BusinessRuleViolation("{$product->name} goes into its default godown; only an approver may send it elsewhere.");
            }
        }
        if ($godown !== null) {
            if ($godown->status !== 'active' || $godown->is_system) {
                throw new BusinessRuleViolation("{$godown->name} cannot be used.");
            }
            if (! $godown->accepts($product)) {
                throw new BusinessRuleViolation("{$godown->name} does not take {$product->name}.");
            }
        }

        return [
            'product_id' => $product->id, 'godown_id' => $godown?->id, 'lot_id' => $lotId, 'quantity_kg' => Weight::kg($kg)->kg,
            'grade' => self::text($row['grade'] ?? null, 40), 'quality_remarks' => self::text($row['quality_remarks'] ?? null), 'note' => self::text($row['note'] ?? null),
        ];
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $fields
     */
    private function move(ProductionBatch $batch, array $from, string $to, array $fields, string $event): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $from, $to, $fields, $event): ProductionBatch {
            $batch = $this->lock($batch, ...$from);
            $batch->forceFill(['status' => $to] + $fields)->save();
            $this->audit->record('production_batch.'.$event, $batch, null, ['number' => $batch->number, 'status' => $to]);

            return $batch;
        });
    }

    private function lock(ProductionBatch $batch, string ...$allowed): ProductionBatch
    {
        /** @var ProductionBatch $fresh */
        $fresh = ProductionBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();
        if (! $fresh->isStaged()) {
            throw new BusinessRuleViolation("Batch {$fresh->number} records stock as it goes; use its own actions.");
        }
        if (! in_array($fresh->status, $allowed, true)) {
            throw new BusinessRuleViolation("Batch {$fresh->number} is ".strtolower(ProductionBatch::STATUS_LABELS[$fresh->status] ?? $fresh->status).'.');
        }

        return $fresh;
    }

    private function assertNotOwn(?string $makerAccountId, string $message): void
    {
        $makerPerson = $makerAccountId ? LoginAccount::query()->whereKey($makerAccountId)->value('person_id') : null;
        if ($makerPerson !== null && $makerPerson === $this->actor->personId() && ! SelfApproval::allowed($this->actor->account())) {
            throw new BusinessRuleViolation($message);
        }
    }

    private function require(string $permission): void
    {
        if (! $this->can($permission)) {
            throw new BusinessRuleViolation("You need '{$permission}' for this.");
        }
    }

    private function can(string $permission): bool
    {
        return $this->actor->account()?->hasPermission($permission) ?? false;
    }

    private static function reason(string $note): void
    {
        if (mb_strlen(trim($note)) < 5) {
            throw new BusinessRuleViolation('Give a reason (at least 5 characters).');
        }
    }

    private static function text(mixed $text, int $max = 2000): ?string
    {
        return filled($text) ? mb_substr(trim((string) $text), 0, $max) : null;
    }
}
