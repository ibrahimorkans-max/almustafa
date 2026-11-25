<?php

declare(strict_types=1);

namespace App\Policies\Production;

use App\Policies\Phase3Policies;

/** Stock movements change only through App\Domain\Inventory\StockMovements, which checks each step. */
final class StockMovementPolicy extends Phase3Policies
{
    protected function viewPermissions(): array
    {
        return ['stock.view', 'requisition.create', 'requisition.approve'];
    }

    protected function createPermissions(): array
    {
        return ['requisition.create'];
    }
}
