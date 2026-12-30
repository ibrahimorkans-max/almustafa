<?php

declare(strict_types=1);

namespace App\Models\Gate;

use App\Domain\Tenancy\BelongsToEntity;
use App\Models\Masters\Party;
use App\Support\Eloquent\AppendOnly;
use App\Support\Eloquent\HasPrintedReceipt;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A gate pass (Gate & weighbridge → Gate passes): what leaves the mill on one vehicle — party, vehicle, bags and
 * the weight of each bag — with its serial number and a verification code (App\Domain\Gate\GatePasses).
 * Append-only: a wrong pass is cancelled with a reason, never changed.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $serial
 * @property string|null $party_id
 * @property string $party_name
 * @property string $vehicle_no
 * @property string|null $gate_entry_id
 * @property int|null $bag_count
 * @property string|null $kg_per_bag
 * @property string|null $total_kg
 * @property string|null $goods
 * @property string $purpose sale | other
 * @property string|null $remarks
 * @property string|null $created_by
 * @property Carbon|null $pass_date the date typed on the pass (null: the day it was issued)
 * @property Carbon $created_at
 * @property-read Party|null $party
 * @property-read GatePassCancellation|null $cancellation
 */
class GatePass extends Model
{
    use AppendOnly;
    use BelongsToEntity;
    use HasPrintedReceipt;
    use HasUuids;

    public const PURPOSES = ['sale' => 'Sale (logo for selling)', 'other' => 'Other (the mill\'s logo)'];

    public $timestamps = false;

    protected $fillable = ['serial', 'party_id', 'party_name', 'vehicle_no', 'gate_entry_id', 'bag_count', 'kg_per_bag', 'total_kg',
        'goods', 'purpose', 'remarks', 'pass_date', 'created_by', 'created_at'];

    protected function casts(): array
    {
        return ['bag_count' => 'integer', 'kg_per_bag' => 'decimal:3', 'total_kg' => 'decimal:3', 'pass_date' => 'date', 'created_at' => 'datetime'];
    }

    /** The date on the pass. */
    public function date(): CarbonInterface
    {
        return $this->pass_date ?? $this->created_at->copy()->timezone('Asia/Karachi');
    }

    /**
     * Passes dated in the period; one made before the date field counts on the day it was issued.
     *
     * @param  Builder<GatePass>  $query
     */
    public function scopeDated(Builder $query, ?CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $query->where(fn (Builder $w) => $w
            ->where(fn (Builder $d) => $d->whereNotNull('pass_date')->when($from, fn (Builder $x) => $x->where('pass_date', '>=', $from->toDateString()))
                ->when($to, fn (Builder $x) => $x->where('pass_date', '<=', $to->toDateString())))
            ->orWhere(fn (Builder $d) => $d->whereNull('pass_date')->when($from, fn (Builder $x) => $x->where('created_at', '>=', $from->utc()))
                ->when($to, fn (Builder $x) => $x->where('created_at', '<', $to->addDay()->utc()))));
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return HasOne<GatePassCancellation, $this> */
    public function cancellation(): HasOne
    {
        return $this->hasOne(GatePassCancellation::class);
    }

    /**
     * The figures the verification code is made over (they never change).
     *
     * @return array<string, string|int>
     */
    public function snapshot(): array
    {
        return [
            'serial' => $this->serial, 'party' => $this->party_name, 'vehicle' => $this->vehicle_no, 'bags' => $this->bag_count === null ? '' : (int) $this->bag_count,
            'kg_per_bag' => (string) $this->kg_per_bag, 'total_kg' => (string) $this->total_kg, 'issued' => $this->created_at->toIso8601ZuluString(),
        ] + ($this->pass_date !== null ? ['date' => $this->pass_date->toDateString()] : []);   // passes made before the date field keep their code
    }
}
