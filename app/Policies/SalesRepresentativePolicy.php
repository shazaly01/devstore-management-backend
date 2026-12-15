<?php

namespace App\Policies;

use App\Models\SalesRepresentative;
use App\Models\User;

class SalesRepresentativePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('sales_representative.view');
    }

    public function view(User $user, SalesRepresentative $salesRepresentative): bool
    {
        return $user->hasPermissionTo('sales_representative.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('sales_representative.create');
    }

    public function update(User $user, SalesRepresentative $salesRepresentative): bool
    {
        return $user->hasPermissionTo('sales_representative.update');
    }

    public function delete(User $user, SalesRepresentative $salesRepresentative): bool
    {
        return $user->hasPermissionTo('sales_representative.delete');
    }

    public function restore(User $user, SalesRepresentative $salesRepresentative): bool
    {
        return $user->hasPermissionTo('sales_representative.delete');
    }

    public function forceDelete(User $user, SalesRepresentative $salesRepresentative): bool
    {
        return false;
    }
}
