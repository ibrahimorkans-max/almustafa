<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Domain\Audit\Auditable;
use App\Domain\Tenancy\BelongsToEntity;
use App\Models\LoginAccount;
use App\Models\Masters\Godown;
use App\Support\Eloquent\HasOptimisticLock;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Stock moved from one godown to another (App\Domain\Inventory\StockMovements): approved, dispatched
 * into transit, then received at the other end — in part or in full.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $number
 * @property Carbon $movement_date
 * @property string $from_godown_id
 * @property string $to_godown_id
 * @property string $status
 * @property string|null $reason
 * @property string|null $remarks
 * @property Carbon|null $submitted_at
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $decision_note
 * @property string|null $dispatched_by
 * @property Carbon|null $dispatched_at
 * @property string|null $received_by
 * @property Carbon|null $received_at
 * @property string|null $created_by
 * @property int $version
 * @property-read Godown $fromGodown
 * @property-read Godown $toGodown
 * @property-read Collection<int, StockMovementItem> $items
 */
class StockMovement extends Model
{
    use Auditable;
    use BelongsToEntity;
    use HasOptimisticLock;
    use HasUuids;
    use TracksCreator;

    public const DRAFT = 'draft';

    public const PENDING = 'pending_approval';

    public const APPROVED = 'approved';

    public const DISPATCHED = 'dispatched';

    public const PARTIAL = 'partially_received';

    public const RECEIVED = 'received';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::DRAFT => 'Draft',
        self::PENDING => 'Pending approval',
        self::APPROVED => 'Approved',
        self::DISPATCHED => 'Dispatched (in transit)',
        self::PARTIAL => 'Partially received',
        self::RECEIVED => 'Received',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
    ];

    public const STATUS_COLORS = [
        self::DRAFT => 'gray', self::PENDING => 'warning', self::APPROVED => 'info', self::DISPATCHED => 'primary',
        self::PARTIAL => 'warning', self::RECEIVED => 'success', self::REJECTED => 'danger', self::CANCELLED => 'gray',
    ];

    protected $fillable = ['number', 'movement_date', 'from_godown_id', 'to_godown_id', 'reason', 'remarks'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT];

    protected function casts(): array
    {
        return [
            'movement_date' => 'date', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'dispatched_at' => 'datetime',
            'received_at' => 'datetime', 'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Godown, $this> */
    public function fromGodown(): BelongsTo
    {
        return $this->belongsTo(Godown::class, 'from_godown_id');
    }

    /** @return BelongsTo<Godown, $this> */
    public function toGodown(): BelongsTo
    {
        return $this->belongsTo(Godown::class, 'to_godown_id');
    }

    /** @return HasMany<StockMovementItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockMovementItem::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return BelongsTo<LoginAccount, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(LoginAccount::class, 'created_by');
    }

    /** @return BelongsTo<LoginAccount, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(LoginAccount::class, 'approved_by');
    }

    public function isEditable(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function hasOpenDiscrepancy(): bool
    {
        return $this->items->contains(fn (StockMovementItem $i) => $i->discrepancy_status === StockMovementItem::DISCREPANCY_OPEN);
    }
}
