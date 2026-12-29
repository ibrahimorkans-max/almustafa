<?php

declare(strict_types=1);

namespace App\Models\Accounts;

use App\Domain\Tenancy\BelongsToEntity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The number printed on the paper receipt of a payment, gate pass, bill or voucher (App\Domain\Accounts\PrintedReceipts).
 *
 * @property string $id
 * @property string $entity_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $number
 * @property string|null $created_by
 */
class PrintedReceipt extends Model
{
    use BelongsToEntity;
    use HasUuids;

    protected $fillable = ['entity_id', 'subject_type', 'subject_id', 'number', 'created_by'];
}
