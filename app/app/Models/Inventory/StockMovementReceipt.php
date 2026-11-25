<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Domain\Tenancy\BelongsToEntity;
use App\Support\Eloquent\AppendOnly;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What one receiving at the destination counted for one item (append-only): a movement may be
 * received in several goes.
 *
 * @property string $id
 * @property string $stock_movement_id
 * @property string $stock_movement_item_id
 * @property string $received_kg
 * @property string $damaged_kg
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class StockMovementReceipt extends Model
{
    use AppendOnly;
    use BelongsToEntity;
    use HasUuids;
    use TracksCreator;

    public $timestamps = false;

    protected $fillable = ['stock_movement_id', 'stock_movement_item_id', 'received_kg', 'damaged_kg', 'note', 'created_at'];

    protected function casts(): array
    {
        return ['received_kg' => 'decimal:3', 'damaged_kg' => 'decimal:3', 'created_at' => 'datetime'];
    }
}
