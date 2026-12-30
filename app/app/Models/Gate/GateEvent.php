<?php

declare(strict_types=1);

namespace App\Models\Gate;

use App\Domain\Tenancy\BelongsToEntity;
use App\Models\LoginAccount;
use App\Support\Eloquent\AppendOnly;
use App\Support\Eloquent\HasPrintedReceipt;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step of a vehicle visit (append-only). `anomaly` records steps that arrived out of
 * the expected order (typical after offline devices sync) — they are kept, not rejected.
 *
 * @property string $id
 * @property string $gate_entry_id
 * @property string $event
 * @property array<string, mixed>|null $data
 * @property string|null $anomaly
 * @property string|null $actor_login_account_id
 * @property string|null $device_id
 * @property Carbon $occurred_at
 * @property Carbon $recorded_at
 * @property int|null $seq running number per vehicle (null on events from before it existed)
 * @property-read LoginAccount|null $actor
 */
class GateEvent extends Model
{
    use AppendOnly;
    use BelongsToEntity;
    use HasPrintedReceipt;
    use HasUuids;

    public $timestamps = false;

    public const EVENTS = [
        'arrived', 'gross_weighed', 'tare_weighed', 'lab_accepted', 'lab_rejected', 'unloaded', 'loaded',
        'slip_issued', 'exited', 'cancelled',
    ];

    protected $fillable = ['entity_id', 'gate_entry_id', 'event', 'data', 'anomaly', 'actor_login_account_id', 'device_id', 'occurred_at', 'recorded_at', 'seq'];

    protected function casts(): array
    {
        return ['data' => 'array', 'occurred_at' => 'datetime', 'recorded_at' => 'datetime'];
    }

    /**
     * Oldest first: when it happened, when it was recorded, then the running number (two steps in the
     * same second keep their order).
     *
     * @param  Builder<GateEvent>  $query
     */
    public function scopeChronological(Builder $query): void
    {
        $query->orderBy('occurred_at')->orderBy('recorded_at')->orderByRaw('COALESCE(seq, 0)');
    }

    /** @param  Builder<GateEvent>  $query */
    public function scopeNewestFirst(Builder $query): void
    {
        $query->orderByDesc('occurred_at')->orderByDesc('recorded_at')->orderByRaw('COALESCE(seq, 0) DESC');
    }

    /** The date on a sales dispatch's gate pass: the one typed, else the day it was issued (passes made before the date field). */
    public function passDate(): CarbonInterface
    {
        $typed = $this->data['date'] ?? null;

        return is_string($typed) ? CarbonImmutable::parse($typed) : $this->occurred_at->copy()->timezone('Asia/Karachi');
    }

    /**
     * Gate passes of sales dispatches dated in the period (passDate()).
     *
     * @param  Builder<GateEvent>  $query
     */
    public function scopeGatePassesDated(Builder $query, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $query->where('event', 'gate_pass_issued')->where(fn (Builder $w) => $w
            ->where(fn (Builder $d) => $d->where('data->date', '>=', $from->toDateString())->where('data->date', '<=', $to->toDateString()))
            ->orWhere(fn (Builder $d) => $d->whereNull('data->date')->where('occurred_at', '>=', $from->utc())->where('occurred_at', '<', $to->addDay()->utc())));
    }

    /** @return BelongsTo<GateEntry, $this> */
    public function gateEntry(): BelongsTo
    {
        return $this->belongsTo(GateEntry::class);
    }

    /** @return BelongsTo<LoginAccount, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(LoginAccount::class, 'actor_login_account_id');
    }
}
