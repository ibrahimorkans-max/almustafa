<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\GodownTypes;
use App\Domain\Inventory\PaddyStockEntries;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockMovements;
use App\Domain\Shared\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Inventory\PaddyLot;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockMovementItem;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Godowns, stock, paddy receiving and stock movements over the API. Every change goes through the same
 * domain services as the screens, which check the person's rights and the business rules.
 */
final class InventoryController extends Controller
{
    private const STEPS = ['submit', 'approve', 'reject', 'dispatch', 'receive', 'close', 'cancel'];

    public function godowns(Request $request): JsonResponse
    {
        $this->need($request, 'stock.view', 'master.view');

        return response()->json(['data' => Godown::query()->where('is_system', false)->orderBy('code')->get()->map(fn (Godown $g) => self::godown($g))->all()]);
    }

    public function storeGodown(Request $request, GodownTypes $types): JsonResponse
    {
        $this->need($request, 'master.manage');
        $data = $request->validate(Godown::writeRules(null) + ['code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/']]);
        if (Godown::query()->where('code', $data['code'])->exists()) {
            return response()->json(['error' => 'duplicate', 'message' => 'A godown with this code exists.'], 422);
        }
        $g = DB::transaction(fn () => Godown::query()->create(array_intersect_key($data, array_flip(Godown::writableFields()))));

        return response()->json(['data' => self::godown($g)], 201);
    }

    public function godownStock(Request $request, string $godown, StockLedger $ledger, StockMovements $moves): JsonResponse
    {
        $this->need($request, 'stock.view');
        $g = Godown::query()->findOrFail($godown);

        return response()->json(['godown' => self::godown($g), 'data' => $this->stockRows(StockBalance::query()->where('godown_id', $g->id), $ledger, $moves)]);
    }

    public function stock(Request $request, StockLedger $ledger, StockMovements $moves): JsonResponse
    {
        $this->need($request, 'stock.view');
        $q = StockBalance::query()->when($request->query('godown_id'), fn ($q, $g) => $q->where('godown_id', $g))
            ->when($request->query('product_id'), fn ($q, $p) => $q->where('product_id', $p));

        return response()->json(['data' => $this->stockRows($q, $ledger, $moves)]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $this->need($request, 'stock.view');
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'product_id' => ['nullable', 'uuid'], 'godown_id' => ['nullable', 'uuid'], 'movement' => ['nullable', 'string', 'max:20'],
            'batch_id' => ['nullable', 'uuid'], 'lot_id' => ['nullable', 'uuid'], 'supplier_id' => ['nullable', 'uuid'], 'reference' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $page = StockEntry::query()->with(['product', 'godown', 'lot'])
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', CarbonImmutable::parse($d, 'Asia/Karachi')->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', CarbonImmutable::parse($d, 'Asia/Karachi')->endOfDay()->utc()))
            ->when($data['product_id'] ?? null, fn ($q, $v) => $q->where('product_id', $v))
            ->when($data['godown_id'] ?? null, fn ($q, $v) => $q->where('godown_id', $v))
            ->when($data['movement'] ?? null, fn ($q, $v) => $q->where('movement', $v))
            ->when($data['batch_id'] ?? null, fn ($q, $v) => $q->where('batch_id', $v))
            ->when($data['lot_id'] ?? null, fn ($q, $v) => $q->where('lot_id', $v))
            ->when($data['supplier_id'] ?? null, fn ($q, $v) => $q->whereIn('lot_id', PaddyLot::query()->where('party_id', $v)->select('id')))
            ->when($data['reference'] ?? null, fn ($q, $v) => $q->where('note', 'like', '%'.$v.'%'))
            ->orderByDesc('occurred_at')->orderByDesc('created_at')->paginate((int) ($data['per_page'] ?? 100));

        return response()->json([
            'data' => collect($page->items())->map(fn (StockEntry $e) => [
                'id' => $e->id, 'date' => $e->occurred_at->toIso8601ZuluString(), 'type' => $e->movement, 'type_label' => StockEntry::MOVEMENT_LABELS[$e->movement] ?? $e->movement,
                'reference' => $e->note, 'product_id' => $e->product_id, 'product' => $e->product->name, 'lot' => $e->lot?->number, 'godown_id' => $e->godown_id, 'godown' => $e->godown->name,
                'stock_in_kg' => bccomp((string) $e->quantity_kg, '0', 3) > 0 ? (string) $e->quantity_kg : '0.000',
                'stock_out_kg' => bccomp((string) $e->quantity_kg, '0', 3) < 0 ? ltrim((string) $e->quantity_kg, '-') : '0.000',
                'batch_id' => $e->batch_id, 'reverses_id' => $e->reverses_id, 'created_by' => $e->created_by,
            ])->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** Paddy receiving: a paddy stock entry, posted at once into the godown as a new lot. */
    public function receivePaddy(Request $request, PaddyStockEntries $entries): JsonResponse
    {
        $this->need($request, 'stock.adjust');
        $data = $request->validate([
            'product_id' => ['required', 'uuid'], 'godown_id' => ['required', 'uuid'], 'entry_date' => ['nullable', 'date_format:Y-m-d'],
            'party_id' => ['nullable', 'uuid'], 'party_name' => ['nullable', 'string', 'max:160'], 'gate_entry_id' => ['nullable', 'uuid'], 'sauda_id' => ['nullable', 'uuid'],
            'registration_no' => ['nullable', 'string', 'max:24'], 'bag_count' => ['nullable', 'integer', 'min:0'],
            'gross_kg' => ['required', 'string'], 'tare_kg' => ['nullable', 'string'], 'rate_paise_per_maund' => ['nullable', 'integer', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $entry = $entries->record($data, post: true);
        } catch (BusinessRuleViolation $e) {
            return response()->json(['error' => 'not_allowed', 'message' => $e->getMessage()], 422);
        }
        $lot = PaddyLot::query()->where('paddy_stock_entry_id', $entry->id)->first();

        return response()->json(['id' => $entry->id, 'number' => $entry->number, 'accepted_kg' => (string) $entry->accepted_kg, 'lot' => $lot?->number, 'lot_id' => $lot?->id], 201);
    }

    public function movements(Request $request): JsonResponse
    {
        $this->need($request, 'stock.view', 'requisition.create', 'requisition.approve');
        $page = StockMovement::query()->with(['fromGodown', 'toGodown', 'items.product', 'items.lot'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('godown_id'), fn ($q, $g) => $q->where(fn ($q) => $q->where('from_godown_id', $g)->orWhere('to_godown_id', $g)))
            ->orderByDesc('created_at')->paginate(min(200, (int) $request->query('per_page', 50)));

        return response()->json(['data' => collect($page->items())->map(fn (StockMovement $m) => self::movement($m))->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function storeMovement(Request $request, StockMovements $moves): JsonResponse
    {
        $data = $request->validate([
            'from_godown_id' => ['required', 'uuid'], 'to_godown_id' => ['required', 'uuid'], 'movement_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:160'], 'remarks' => ['nullable', 'string', 'max:2000'], 'submit' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*.product_id' => ['required', 'uuid'], 'items.*.quantity_kg' => ['required', 'string'],
            'items.*.lot_id' => ['nullable', 'uuid'], 'items.*.note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->domain(fn () => self::movement($moves->create(
            Godown::query()->findOrFail($data['from_godown_id']), Godown::query()->findOrFail($data['to_godown_id']), array_values($data['items']),
            isset($data['movement_date']) ? CarbonImmutable::parse($data['movement_date']) : null, $data['reason'] ?? null, $data['remarks'] ?? null, (bool) ($data['submit'] ?? false),
        )->load(['fromGodown', 'toGodown', 'items.product', 'items.lot'])), 201);
    }

    public function showMovement(Request $request, string $movement): JsonResponse
    {
        $this->need($request, 'stock.view', 'requisition.create', 'requisition.approve');

        return response()->json(['data' => self::movement(StockMovement::query()->with(['fromGodown', 'toGodown', 'items.product', 'items.lot'])->findOrFail($movement))]);
    }

    /** submit | approve | reject | dispatch | receive | close | cancel */
    public function movementStep(Request $request, string $movement, string $action, StockMovements $moves): JsonResponse
    {
        abort_unless(in_array($action, self::STEPS, true), 404);
        $m = StockMovement::query()->findOrFail($movement);
        $note = $request->input('note');

        return $this->domain(fn () => self::movement((match ($action) {
            'submit' => $moves->submit($m),
            'approve' => $moves->approve($m, $note),
            'reject' => $moves->reject($m, (string) $note),
            'dispatch' => $moves->dispatch($m, (array) $request->input('quantities', []), $note),
            'receive' => $moves->receive($m, (array) $request->input('items', []), $note),
            'close' => $moves->closeReceiving($m, (string) $note),
            'cancel' => $moves->cancel($m, (string) $note),
        })->fresh(['fromGodown', 'toGodown', 'items.product', 'items.lot'])));
    }

    public function resolveItem(Request $request, string $item, StockMovements $moves): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:write_off,return,accept'], 'note' => ['required', 'string', 'min:5', 'max:1000']]);
        $i = StockMovementItem::query()->findOrFail($item);

        return $this->domain(fn () => ['id' => $moves->resolve($i, $data['action'], $data['note'])->id, 'discrepancy_status' => $i->fresh()?->discrepancy_status]);
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<array<string, mixed>> */
    private function stockRows($query, StockLedger $ledger, StockMovements $moves): array
    {
        return $query->with(['product', 'godown'])->where('quantity_kg', '<>', 0)->get()->map(fn (StockBalance $b) => [
            'product_id' => $b->product_id, 'product' => $b->product->name, 'category' => $b->product->category, 'godown_id' => $b->godown_id, 'godown' => $b->godown->name,
            'on_hand_kg' => (string) $b->quantity_kg, 'reserved_kg' => $moves->reservedKg($b->product_id, $b->godown_id),
            'available_kg' => bcsub((string) $b->quantity_kg, $moves->reservedKg($b->product_id, $b->godown_id), 3),
            'in_transit_to_kg' => $moves->inTransitTo($b->product_id, $b->godown_id),
            'lots' => $b->product->category === 'paddy' ? $ledger->lotsIn($b->product, $b->godown) : [],
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    private static function godown(Godown $g): array
    {
        return ['id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'type' => $g->type, 'location' => $g->address, 'description' => $g->description,
            'responsible_person' => $g->responsible_person, 'contact_number' => $g->contact_number, 'capacity_kg' => $g->capacity_kg,
            'allowed_categories' => $g->allowed_categories, 'status' => $g->status];
    }

    /** @return array<string, mixed> */
    private static function movement(StockMovement $m): array
    {
        return [
            'id' => $m->id, 'number' => $m->number, 'date' => $m->movement_date->toDateString(), 'status' => $m->status,
            'from_godown_id' => $m->from_godown_id, 'from_godown' => $m->fromGodown->name, 'to_godown_id' => $m->to_godown_id, 'to_godown' => $m->toGodown->name,
            'reason' => $m->reason, 'remarks' => $m->remarks, 'requested_by' => $m->created_by, 'approved_by' => $m->approved_by,
            'dispatched_at' => $m->dispatched_at?->toIso8601ZuluString(), 'received_at' => $m->received_at?->toIso8601ZuluString(),
            'items' => $m->items->map(fn (StockMovementItem $i) => [
                'id' => $i->id, 'product_id' => $i->product_id, 'product' => $i->product->name, 'lot_id' => $i->lot_id, 'lot' => $i->lot?->number,
                'quantity_kg' => (string) $i->quantity_kg, 'dispatched_kg' => (string) $i->dispatched_kg, 'received_kg' => (string) $i->received_kg,
                'damaged_kg' => (string) $i->damaged_kg, 'shortage_kg' => (string) $i->shortage_kg, 'on_the_road_kg' => $i->onTheRoadKg(),
                'discrepancy_status' => $i->discrepancy_status,
            ])->all(),
        ];
    }

    private function need(Request $request, string ...$any): void
    {
        $me = $request->user();
        abort_unless($me instanceof LoginAccount && collect($any)->contains(fn (string $p) => $me->hasPermission($p)), 403, 'You need one of: '.implode(', ', $any).'.');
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
