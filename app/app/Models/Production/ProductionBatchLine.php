<?php

declare(strict_types=1);

namespace App\Models\Production;

use App\Domain\Audit\Auditable;
use App\Domain\Tenancy\BelongsToEntity;
use App\Models\Inventory\PaddyLot;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line entered on a batch that goes through approval and posting (workflow "staged"): paddy to be
 * consumed, a product that came off the line, or moisture lost in drying. Lines move no stock; posting
 * the batch turns them into production logs and stock ledger rows. They can be changed until then.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $batch_id
 * @property string $kind
 * @property string|null $product_id
 * @property string|null $godown_id
 * @property string|null $lot_id
 * @property string $quantity_kg
 * @property string|null $grade
 * @property string|null $quality_remarks
 * @property string|null $note
 * @property-read Product|null $product
 * @property-read Godown|null $godown
 * @property-read PaddyLot|null $lot
 */
class ProductionBatchLine extends Model
{
    use Auditable;
    use BelongsToEntity;
    use HasUuids;
    use TracksCreator;

    public const INPUT = 'input';

    public const OUTPUT = 'output';

    public const MOISTURE_LOSS = 'moisture_loss';

    protected $fillable = ['batch_id', 'kind', 'product_id', 'godown_id', 'lot_id', 'quantity_kg', 'grade', 'quality_remarks', 'note'];

    protected function casts(): array
    {
        return ['quantity_kg' => 'decimal:3'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Godown, $this> */
    public function godown(): BelongsTo
    {
        return $this->belongsTo(Godown::class);
    }

    /** @return BelongsTo<PaddyLot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(PaddyLot::class, 'lot_id');
    }
}
