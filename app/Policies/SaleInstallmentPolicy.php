<?php

namespace App\Policies;

use App\Models\SaleInstallment;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SaleInstallmentPolicy
{
    use HandlesAuthorization;

    /**
     * صلاحية استعراض شاشة السدادات والمستحقات اليومية وتقرير المديونيات الأسبوعي
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('installment.view');
    }

    /**
     * صلاحية عرض تفاصيل قسط محدد
     */
    public function view(User $user, SaleInstallment $installment): bool
    {
        return $user->hasPermissionTo('installment.view');
    }

    /**
     * صلاحية تحصيل قسط وتوليد سند قبض مالي مرتبط به
     */
    public function collect(User $user, ?SaleInstallment $installment = null): bool
    {
        return $user->hasPermissionTo('installment.collect');
    }
}