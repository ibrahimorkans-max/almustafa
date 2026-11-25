<?php

declare(strict_types=1);

namespace App\Models\Production;

use App\Domain\Audit\Auditable;
use App\Domain\Tenancy\BelongsToEntity;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A cost of milling one batch besides the paddy (labour, electricity …), used for the batch's cost
 * per kg. It is costing only: the money itself is booked where it is paid (wages, bills, expenses).
 *
 * @property string $id
 * @property string $batch_id
 * @property string $kind
 * @property int $amount_paise
 * @property string|null $note
 */
class ProductionBatchCost extends Model
{
    use Auditable;
    use BelongsToEntity;
    use HasUuids;
    use TracksCreator;

    public const KINDS = [
        'labour' => 'Labour', 'electricity' => 'Electricity', 'machinery' => 'Machinery', 'processing' => 'Processing',
        'packaging' => 'Packaging', 'other' => 'Other expenses',
    ];

    protected $fillable = ['batch_id', 'kind', 'amount_paise', 'note'];

    protected function casts(): array
    {
        return ['amount_paise' => 'integer'];
    }
}
