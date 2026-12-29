<?php

declare(strict_types=1);

namespace App\Support\Eloquent;

use App\Models\Accounts\PrintedReceipt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A record that can carry the number of its paper receipt beside the system's own number.
 *
 * @mixin Model
 *
 * @property-read PrintedReceipt|null $printedReceipt
 */
trait HasPrintedReceipt
{
    /** @return HasOne<PrintedReceipt, $this> */
    public function printedReceipt(): HasOne
    {
        return $this->hasOne(PrintedReceipt::class, 'subject_id')->where('subject_type', $this->getTable());
    }
}
