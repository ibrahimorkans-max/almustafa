<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Tenancy\BelongsToEntity;
use App\Support\Eloquent\TracksCreator;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One of the mill's own internet lines (an IP or CIDR range). Sign-ins from it are trusted for everyone of the mill.
 *
 * @property string $id
 * @property string $entity_id
 * @property string $cidr
 * @property string $label
 */
class MillNetwork extends Model
{
    use Auditable;
    use BelongsToEntity;
    use HasUuids;
    use TracksCreator;

    protected $fillable = ['cidr', 'label'];
}
