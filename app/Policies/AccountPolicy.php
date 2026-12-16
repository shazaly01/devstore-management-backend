<?php

namespace App\Policies;

use App\Models\Account;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class AccountPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('account.view');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Account $account): bool
    {
        return $user->hasPermissionTo('account.view');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('account.create');
    }

    /**
     * Determine whether the user can update the model.
     * ملاحظة: حماية الحقول الهيكلية للحسابات القياسية والمرتبطة تتم بدقة داخل AccountController::update
     * للسماح فقط بتبديل خيار requires_cost_center مع منع أي تعديل هيكلي.
     */
    public function update(User $user, Account $account): bool
    {
        return $user->hasPermissionTo('account.update');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Account $account): bool
    {
        // الحسابات القياسية المثبتة أو التي تحتوي على أبناء أو قيود أو ارتباطات مساعدة لا يمكن حذفها
        if (
            $account->isProtectedSystemAccount()
            || $account->children()->exists()
            || $account->journalLines()->exists()
            || $account->hasSubLedgerLinks()
        ) {
            return false;
        }

        return $user->hasPermissionTo('account.delete');
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Account $account): bool
    {
        return $user->hasPermissionTo('account.delete');
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Account $account): bool
    {
        return false; // يمنع الحذف النهائي تماماً في النظام المالي لضمان المرجعية التاريخية
    }
}
