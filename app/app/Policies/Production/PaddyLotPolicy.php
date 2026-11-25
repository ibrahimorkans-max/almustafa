<?php

declare(strict_types=1);

namespace App\Policies\Production;

use App\Policies\Phase3Policies;

/** Paddy lots are made by receipts only; anyone who sees stock or production may look them up. */
final class PaddyLotPolicy extends Phase3Policies
{
    protected function viewPermissions(): array
    {
        return ['stock.view', 'production.view'];
    }

    protected function createPermissions(): array
    {
        return [];
    }
}
