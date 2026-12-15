<?php

namespace App\Policies;

use App\Models\FiscalYear;
use App\Models\User;

class FiscalYearPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('fiscal_year.view');
    }

    public function view(User $user, FiscalYear $fiscalYear): bool
    {
        return $user->hasPermissionTo('fiscal_year.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('fiscal_year.create');
    }

    public function update(User $user, FiscalYear $fiscalYear): bool
    {
        return $user->hasPermissionTo('fiscal_year.update');
    }

    public function delete(User $user, FiscalYear $fiscalYear): bool
    {
        return $user->hasPermissionTo('fiscal_year.delete');
    }

    public function close(User $user, FiscalYear $fiscalYear): bool
    {
        return $user->hasPermissionTo('fiscal_year.update');
    }

    public function reopen(User $user, FiscalYear $fiscalYear): bool
    {
        return $user->hasPermissionTo('fiscal_year.update');
    }
}
