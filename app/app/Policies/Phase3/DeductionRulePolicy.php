<?php

declare(strict_types=1);

namespace App\Policies\Phase3;

use App\Models\LoginAccount;
use App\Policies\Phase3Policies;
use App\Support\TenantFeatureFlags;
use Illuminate\Database\Eloquent\Model;

final class DeductionRulePolicy extends Phase3Policies
{
    /** Nobody of a customer this feature is hidden from (the SaaS owner's choice). */
    protected function any(LoginAccount $user, array $permissions): bool
    {
        return ! TenantFeatureFlags::hidesLabTests() && parent::any($user, $permissions);
    }

    protected function viewPermissions(): array
    {
        return ['lab.test', 'lab.decide', 'master.view'];
    }

    protected function createPermissions(): array
    {
        return ['master.manage'];
    }

    public function update(LoginAccount $user, Model $record): bool
    {
        return $this->any($user, ['master.manage']);
    }
}
