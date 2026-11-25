<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Domain\Audit\Auditable;
use App\Domain\Tenancy\BelongsToEntity;
use App\Models\Masters\Product;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One product on a stock movement. dispatched = received + damaged + shortage + still on the road.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $stock_movement_id
 * @property string $product_id
 * @property string|null $lot_id
 * @property string $quantity_kg
 * @property string $dispatched_kg
 * @property string $received_kg
 * @property string $damaged_kg
 * @property string $shortage_kg
 * @property string $discrepancy_status
 * @property string|null $discrepancy_note
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $note
 * @property-read Product $product
 * @property-read PaddyLot|null $lot
 * @property-read StockMovement $movement
 */
class StockMovementItem extends Model
{
    use Auditable;
    use BelongsToEntity;
    use HasUuids;

    public const DISCREPANCY_NONE = 'none';

    public const DISCREPANCY_OPEN = 'open';

    public const DISCREPANCY_WRITTEN_OFF = 'written_off';

    public const DISCREPANCY_RETURNED = 'returned';

    public const DISCREPANCY_ACCEPTED = 'accepted';

    protected $fillable = ['stock_movement_id', 'product_id', 'lot_id', 'quantity_kg', 'note'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'dispatched_kg' => '0.000', 'received_kg' => '0.000', 'damaged_kg' => '0.000', 'shortage_kg' => '0.000',
        'discrepancy_status' => self::DISCREPANCY_NONE,
    ];

    protected function casts(): array
    {
        return [
            'quantity_kg' => 'decimal:3', 'dispatched_kg' => 'decimal:3', 'received_kg' => 'decimal:3',
            'damaged_kg' => 'decimal:3', 'shortage_kg' => 'decimal:3', 'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<PaddyLot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(PaddyLot::class, 'lot_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    /** Dispatched but neither received, reported damaged nor declared short yet. */
    public function onTheRoadKg(): string
    {
        return bcsub(bcsub(bcsub((string) $this->dispatched_kg, (string) $this->received_kg, 3), (string) $this->damaged_kg, 3), (string) $this->shortage_kg, 3);
    }
}
