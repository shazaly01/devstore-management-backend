<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;

class EmployeePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('employee.view');
    }

    public function view(User $user, Employee $employee): bool
    {
        return $user->hasPermissionTo('employee.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('employee.create');
    }

    public function update(User $user, Employee $employee): bool
    {
        return $user->hasPermissionTo('employee.update');
    }

    /**
     * صلاحية الحذف فقط؛ منع حذف موظف له حركات يتم في الـ Controller برسالة واضحة
     * (الموظفون يشتركون في الحساب التجميعي 2104 فلا يصح فحص حركات الحساب نفسه هنا)
     */
    public function delete(User $user, Employee $employee): bool
    {
        return $user->hasPermissionTo('employee.delete');
    }

    /**
     * ترحيل رواتب الشهر وصرفها جماعياً وإلغاء الترحيل
     */
    public function payroll(User $user): bool
    {
        return $user->hasPermissionTo('employee.payroll');
    }

    public function restore(User $user, Employee $employee): bool
    {
        return $user->hasPermissionTo('employee.delete');
    }

    public function forceDelete(User $user, Employee $employee): bool
    {
        return false;
    }
}
