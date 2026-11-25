<?php

declare(strict_types=1);

namespace App\Models\Production;

use App\Domain\Audit\Auditable;
use App\Domain\Sync\FeedsSync;
use App\Domain\Tenancy\BelongsToEntity;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Support\Eloquent\HasOptimisticLock;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A milling run of one paddy variety. input_kg / output_kg are projections of its logs; the
 * yield is frozen into yield_snapshot when the batch is closed.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $number
 * @property string $paddy_product_id
 * @property string|null $line
 * @property string|null $planned_kg
 * @property string|null $supervisor_login_account_id
 * @property string $status
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property string $input_kg
 * @property string $output_kg
 * @property array<string, mixed>|null $yield_snapshot
 * @property string|null $notes
 * @property int $version
 * @property string $workflow direct (each log moves stock) | staged (lines, then approval and posting)
 * @property string|null $shift
 * @property string|null $machine
 * @property string|null $operator_login_account_id
 * @property string|null $moisture_percent
 * @property string|null $source_godown_id
 * @property string|null $floor_godown_id
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $submitted_at
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $decision_note
 * @property Carbon|null $completed_at
 * @property string|null $posted_by
 * @property Carbon|null $posted_at
 * @property string|null $loss_note
 * @property string|null $reversal_requested_by
 * @property Carbon|null $reversal_requested_at
 * @property string|null $reversal_reason
 * @property string|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property-read Product $paddy
 * @property-read LoginAccount|null $supervisor
 */
class ProductionBatch extends Model
{
    use Auditable;
    use BelongsToEntity;
    use FeedsSync;
    use HasOptimisticLock;
    use HasUuids;
    use TracksCreator;

    public const SYNC_TYPE = 'production_batch';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    // A batch with approval and posting (workflow "staged"): draft → pending_approval → approved → in_progress
    // → completed → posted (stock moves) → reversed; or rejected / cancelled before posting.
    public const DIRECT = 'direct';

    public const STAGED = 'staged';

    public const DRAFT = 'draft';

    public const PENDING = 'pending_approval';

    public const APPROVED = 'approved';

    public const IN_PROGRESS = 'in_progress';

    public const COMPLETED = 'completed';

    public const POSTED = 'posted';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const REVERSED = 'reversed';

    public const STATUS_LABELS = [
        self::OPEN => 'Open', self::CLOSED => 'Closed', self::DRAFT => 'Draft', self::PENDING => 'Pending approval', self::APPROVED => 'Approved',
        self::IN_PROGRESS => 'In progress', self::COMPLETED => 'Completed', self::POSTED => 'Posted', self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled', self::REVERSED => 'Reversed',
    ];

    public const STATUS_COLORS = [
        self::OPEN => 'warning', self::CLOSED => 'success', self::DRAFT => 'gray', self::PENDING => 'warning', self::APPROVED => 'info',
        self::IN_PROGRESS => 'primary', self::COMPLETED => 'info', self::POSTED => 'success', self::REJECTED => 'danger',
        self::CANCELLED => 'gray', self::REVERSED => 'danger',
    ];

    /** Lines (inputs, outputs, moisture) may be entered or changed in these states. */
    public const ENTRY_STATES = [self::DRAFT, self::APPROVED, self::IN_PROGRESS];

    public function toSyncArray(LoginAccount $viewer): array
    {
        return [
            'id' => $this->id, 'version' => $this->version, 'number' => $this->number,
            'paddy_product_id' => $this->paddy_product_id, 'line' => $this->line, 'status' => $this->status,
            'opened_at' => $this->opened_at->toIso8601ZuluString('millisecond'),
            'closed_at' => $this->closed_at?->toIso8601ZuluString('millisecond'),
            'input_kg' => $this->input_kg, 'output_kg' => $this->output_kg,
        ];
    }

    protected $fillable = [
        'number', 'paddy_product_id', 'line', 'planned_kg', 'supervisor_login_account_id', 'opened_at', 'notes',
        'workflow', 'shift', 'machine', 'operator_login_account_id', 'moisture_percent', 'source_godown_id', 'floor_godown_id', 'started_at', 'ended_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::OPEN, 'workflow' => self::DIRECT, 'input_kg' => '0.000', 'output_kg' => '0.000'];

    /** @var list<string> */
    protected array $auditIgnored = ['input_kg', 'output_kg'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime', 'closed_at' => 'datetime', 'archived_at' => 'datetime', 'input_kg' => 'decimal:3', 'output_kg' => 'decimal:3',
            'yield_snapshot' => 'array', 'version' => 'integer', 'moisture_percent' => 'decimal:2',
            'started_at' => 'datetime', 'ended_at' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'completed_at' => 'datetime',
            'posted_at' => 'datetime', 'reversal_requested_at' => 'datetime', 'reversed_at' => 'datetime',
        ];
    }

    /** A direct batch still taking logs. */
    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isStaged(): bool
    {
        return $this->workflow === self::STAGED;
    }

    /** Lines may be entered or changed. */
    public function takesLines(): bool
    {
        return $this->isStaged() && in_array($this->status, self::ENTRY_STATES, true);
    }

    /** Stock has moved for it and it is final (closed direct batch, or posted staged batch). */
    public function isFinal(): bool
    {
        return in_array($this->status, [self::CLOSED, self::POSTED], true);
    }

    /** @return HasMany<ProductionBatchLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ProductionBatchLine::class, 'batch_id')->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<ProductionBatchCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(ProductionBatchCost::class, 'batch_id')->orderBy('created_at');
    }

    /** @return BelongsTo<LoginAccount, $this> */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(LoginAccount::class, 'operator_login_account_id');
    }

    /** @return BelongsTo<Godown, $this> */
    public function sourceGodown(): BelongsTo
    {
        return $this->belongsTo(Godown::class, 'source_godown_id');
    }

    /** @return BelongsTo<Godown, $this> */
    public function floorGodown(): BelongsTo
    {
        return $this->belongsTo(Godown::class, 'floor_godown_id');
    }

    /** @return BelongsTo<LoginAccount, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(LoginAccount::class, 'supervisor_login_account_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function paddy(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'paddy_product_id');
    }

    /** @return HasMany<ProductionLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(ProductionLog::class, 'batch_id')->orderBy('period_start')->orderBy('created_at');
    }
}
