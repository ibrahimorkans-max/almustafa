<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Domain\Audit\Auditable;
use App\Domain\Tenancy\BelongsToEntity;
use App\Models\Masters\Godown;
use App\Models\Masters\Party;
use App\Models\Masters\Product;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One receipt of paddy (a vehicle at the gate, or a paddy stock entry): its supplier, moisture and
 * quality. Where it is now and how much is left come from the stock ledger rows that carry its id.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $number
 * @property string $product_id
 * @property string|null $party_id
 * @property string|null $gate_entry_id
 * @property string|null $paddy_stock_entry_id
 * @property string|null $sauda_id
 * @property string $godown_id
 * @property string $received_kg
 * @property string|null $moisture_percent
 * @property string|null $quality
 * @property string|null $vehicle_number
 * @property int|null $rate_paise_per_kg
 * @property Carbon $received_at
 * @property string|null $remarks
 * @property-read Product $product
 * @property-read Party|null $party
 * @property-read Godown $godown
 */
class PaddyLot extends Model
{
    use Auditable;
    use BelongsToEntity;
    use HasUuids;
    use TracksCreator;

    protected $fillable = [
        'number', 'product_id', 'party_id', 'gate_entry_id', 'paddy_stock_entry_id', 'sauda_id', 'godown_id', 'received_kg',
        'moisture_percent', 'quality', 'vehicle_number', 'rate_paise_per_kg', 'received_at', 'remarks',
    ];

    protected function casts(): array
    {
        return ['received_kg' => 'decimal:3', 'moisture_percent' => 'decimal:2', 'rate_paise_per_kg' => 'integer', 'received_at' => 'datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<Godown, $this> */
    public function godown(): BelongsTo
    {
        return $this->belongsTo(Godown::class);
    }

    public function label(): string
    {
        return $this->number.($this->party?->name ? ' · '.$this->party->name : '');
    }
}
