<?php

namespace App\Policies;

use App\Models\CostCenter;
use App\Models\User;

class CostCenterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('cost_center.view');
    }

    public function view(User $user, CostCenter $costCenter): bool
    {
        return $user->hasPermissionTo('cost_center.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('cost_center.create');
    }

    public function update(User $user, CostCenter $costCenter): bool
    {
        return $user->hasPermissionTo('cost_center.update');
    }

    public function delete(User $user, CostCenter $costCenter): bool
    {
        return $user->hasPermissionTo('cost_center.delete');
    }

    public function restore(User $user, CostCenter $costCenter): bool
    {
        return $user->hasPermissionTo('cost_center.delete');
    }

    public function forceDelete(User $user, CostCenter $costCenter): bool
    {
        return false;
    }
}
