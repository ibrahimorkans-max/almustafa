<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\PaddyLots;
use App\Domain\Production\BatchCosting;
use App\Domain\Production\BatchWorkflow;
use App\Domain\Production\ProductionMetrics;
use App\Domain\Shared\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\LoginAccount;
use App\Models\Production\ProductionBatch;
use App\Models\Production\ProductionBatchLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Production batches with approval and posting, over the API (App\Domain\Production\BatchWorkflow checks
 * rights and rules), and the production figures.
 */
final class ProductionController extends Controller
{
    private const STEPS = ['submit', 'approve', 'reject', 'start', 'complete', 'reopen', 'post', 'reverse', 'approve-reversal', 'cancel', 'inputs', 'outputs', 'moisture', 'costs'];

    public function index(Request $request): JsonResponse
    {
        $this->need($request, 'production.view');
        $page = ProductionBatch::query()->with('paddy')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('workflow'), fn ($q, $w) => $q->where('workflow', $w))
            ->orderByDesc('opened_at')->paginate(min(200, (int) $request->query('per_page', 50)));

        return response()->json(['data' => collect($page->items())->map(fn (ProductionBatch $b) => self::brief($b))->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function store(Request $request, BatchWorkflow $flow): JsonResponse
    {
        $data = $request->validate([
            'paddy_product_id' => ['required', 'uuid'], 'source_godown_id' => ['required', 'uuid'], 'floor_godown_id' => ['nullable', 'uuid'],
            'planned_kg' => ['required', 'string'], 'opened_at' => ['nullable', 'date'], 'line' => ['nullable', 'string', 'max:60'], 'shift' => ['nullable', 'string', 'max:30'],
            'machine' => ['nullable', 'string', 'max:60'], 'operator_login_account_id' => ['nullable', 'uuid'], 'supervisor_login_account_id' => ['nullable', 'uuid'],
            'moisture_percent' => ['nullable', 'numeric'], 'notes' => ['nullable', 'string', 'max:2000'], 'submit' => ['nullable', 'boolean'],
        ]);

        return $this->domain(fn () => $this->full($flow->plan($data, (bool) ($data['submit'] ?? false)), $flow), 201);
    }

    public function show(Request $request, string $batch, BatchWorkflow $flow): JsonResponse
    {
        $this->need($request, 'production.view');

        return response()->json(['data' => $this->full(ProductionBatch::query()->findOrFail($batch), $flow)]);
    }

    /**
     * submit | approve | reject | start | complete | reopen | post | reverse (ask) | approve-reversal | cancel,
     * and inputs | outputs | moisture | costs (replace those lines: {"rows": [...]}).
     */
    public function step(Request $request, string $batch, string $action, BatchWorkflow $flow): JsonResponse
    {
        abort_unless(in_array($action, self::STEPS, true), 404);
        $b = ProductionBatch::query()->findOrFail($batch);
        $note = $request->input('note');
        $rows = array_values((array) $request->input('rows', []));

        return $this->domain(fn () => $this->full(match ($action) {
            'submit' => $flow->submit($b),
            'approve' => $flow->approve($b, $note),
            'reject' => $flow->reject($b, (string) $note),
            'start' => $flow->start($b),
            'complete' => $flow->complete($b),
            'reopen' => $flow->reopen($b),
            'post' => $flow->post($b, $request->input('loss_note')),
            'reverse' => $flow->requestReversal($b, (string) $note),
            'approve-reversal' => $flow->approveReversal($b),
            'cancel' => $flow->cancel($b, (string) $note),
            'inputs' => $flow->setLines($b, ProductionBatchLine::INPUT, array_map(fn (array $r) => $r + ['product_id' => $b->paddy_product_id], $rows)),
            'outputs' => $flow->setLines($b, ProductionBatchLine::OUTPUT, $rows),
            'moisture' => $flow->setLines($b, ProductionBatchLine::MOISTURE_LOSS, $rows),
            'costs' => $flow->setCosts($b, $rows),
        }, $flow));
    }

    public function recovery(Request $request): JsonResponse
    {
        $this->need($request, 'production.view');

        return response()->json(['data' => (new ProductionMetrics($request->query()))->batchRows()]);
    }

    public function summary(Request $request): JsonResponse
    {
        $this->need($request, 'production.view');
        $m = new ProductionMetrics($request->query());

        return response()->json(['filters' => array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v, $m->filters()),
            'kpis' => $m->kpis(), 'by_product' => $m->byProduct(), 'godown_stock' => $m->godownStock()]);
    }

    /** @return array<string, mixed> */
    private function full(ProductionBatch $b, BatchWorkflow $flow): array
    {
        $b->refresh()->load(['paddy', 'lines.product', 'lines.godown', 'lines.lot', 'costs']);
        $me = auth()->user();

        return self::brief($b) + [
            'source_godown_id' => $b->source_godown_id, 'floor_godown_id' => $b->floor_godown_id, 'shift' => $b->shift, 'machine' => $b->machine,
            'operator_login_account_id' => $b->operator_login_account_id, 'moisture_percent' => $b->moisture_percent,
            'approved_by' => $b->approved_by, 'posted_by' => $b->posted_by, 'posted_at' => $b->posted_at?->toIso8601ZuluString(),
            'reversal_requested' => $b->reversal_requested_at !== null, 'reversal_reason' => $b->reversal_reason, 'loss_note' => $b->loss_note,
            'lines' => $b->lines->map(fn (ProductionBatchLine $l) => ['id' => $l->id, 'kind' => $l->kind, 'product_id' => $l->product_id, 'product' => $l->product?->name,
                'godown_id' => $l->godown_id, 'lot_id' => $l->lot_id, 'lot' => $l->lot?->number, 'quantity_kg' => (string) $l->quantity_kg, 'grade' => $l->grade,
                'quality_remarks' => $l->quality_remarks])->all(),
            'recovery' => $b->isStaged() ? $flow->summary($b)['recovery'] : null,
            'lots' => $b->isFinal() ? app(PaddyLots::class)->ofBatch($b) : [],
            'costing' => $me instanceof LoginAccount && $me->hasPermission('production.cost.view') ? app(BatchCosting::class)->of($b) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function brief(ProductionBatch $b): array
    {
        return ['id' => $b->id, 'number' => $b->number, 'workflow' => $b->workflow, 'status' => $b->status, 'paddy_product_id' => $b->paddy_product_id,
            'paddy' => $b->paddy?->name, 'planned_kg' => $b->planned_kg, 'input_kg' => (string) $b->input_kg, 'output_kg' => (string) $b->output_kg,
            'opened_at' => $b->opened_at->toIso8601ZuluString(), 'closed_at' => $b->closed_at?->toIso8601ZuluString()];
    }

    private function need(Request $request, string $permission): void
    {
        $me = $request->user();
        abort_unless($me instanceof LoginAccount && $me->hasPermission($permission), 403, "You need '{$permission}'.");
    }

    private function domain(callable $fn, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['data' => $fn()], $status);
        } catch (BusinessRuleViolation $e) {
            return response()->json(['error' => 'not_allowed', 'message' => $e->getMessage()], 422);
        }
    }
}
