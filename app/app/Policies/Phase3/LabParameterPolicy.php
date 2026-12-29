<?php

declare(strict_types=1);

namespace App\Policies\Phase3;

use App\Models\LoginAccount;
use App\Policies\Phase3Policies;
use App\Support\TenantFeatureFlags;
use Illuminate\Database\Eloquent\Model;

/** The lab tests and their limits: seen by the lab and purchase staff, set by whoever holds lab.limits. */
final class LabParameterPolicy extends Phase3Policies
{
    /** Nobody of a customer this feature is hidden from (the SaaS owner's choice). */
    protected function any(LoginAccount $user, array $permissions): bool
    {
        return ! TenantFeatureFlags::hidesLabTests() && parent::any($user, $permissions);
    }

    protected function viewPermissions(): array
    {
        return ['lab.limits', 'lab.test', 'lab.decide', 'purchase.negotiate', 'purchase.approve'];
    }

    protected function createPermissions(): array
    {
        return ['lab.limits'];
    }

    public function update(LoginAccount $user, Model $record): bool
    {
        return $user->hasPermission('lab.limits');
    }
}
