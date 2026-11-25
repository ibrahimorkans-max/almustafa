<?php

declare(strict_types=1);

namespace App\Policies\Production;

use App\Models\LoginAccount;
use App\Models\Masters\GodownType;

/** The mill's list of godown types: seen with the masters, changed by whoever manages masters. */
final class GodownTypePolicy
{
    public function viewAny(LoginAccount $user): bool
    {
        return $user->hasPermission('master.view');
    }

    public function view(LoginAccount $user, GodownType $type): bool
    {
        return $user->hasPermission('master.view');
    }

    public function create(LoginAccount $user): bool
    {
        return $user->hasPermission('master.manage');
    }

    public function update(LoginAccount $user, GodownType $type): bool
    {
        return $user->hasPermission('master.manage') && $type->code !== 'transit';
    }

    public function delete(LoginAccount $user, GodownType $type): bool
    {
        return false;
    }

    public function deleteAny(LoginAccount $user): bool
    {
        return false;
    }
}
