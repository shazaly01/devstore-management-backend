<?php

namespace App\Policies;

use App\Models\Purchase;
use App\Models\User;

class PurchasePolicy
{
    /**
     * تحديد من يستطيع استعراض قائمة الفواتير والمرتجع
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('purchase.view');
    }

    /**
     * تحديد من يستطيع عرض تفاصيل فاتورة مشتريات معينة
     */
    public function view(User $user, Purchase $purchase): bool
    {
        return $user->hasPermissionTo('purchase.view');
    }

    /**
     * تحديد من يستطيع إنشاء فاتورة (سواء كمسودة أو مرحلة مباشرة)
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('purchase.draft')
            || $user->hasPermissionTo('purchase.confirm')
            || $user->hasPermissionTo('purchase.create');
    }

    /**
     * صلاحية الحفظ في وضع المسودة
     */
    public function createDraft(User $user): bool
    {
        return $user->hasPermissionTo('purchase.draft');
    }

    /**
     * صلاحية إنشاء فاتورة مؤكدة ومرحّلة مباشرة
     */
    public function createConfirmed(User $user): bool
    {
        return $user->hasPermissionTo('purchase.confirm')
            || $user->hasPermissionTo('purchase.create');
    }

    /**
     * صلاحية اعتماد وترحيل فاتورة موجودة في وضع المسودة
     */
    public function confirm(User $user, Purchase $purchase): bool
    {
        if (!$purchase->isDraft()) {
            return false;
        }

        return $user->hasPermissionTo('purchase.confirm');
    }

    /**
     * تحديد من يستطيع تعديل الفاتورة:
     * - المسودة: يمكن تعديلها بصلاحية المسودة أو الاعتماد أو التعديل.
     * - المؤكدة: يقتصر تعديلها على من يملك صلاحية التعديل (المدير).
     */
    public function update(User $user, Purchase $purchase): bool
    {
        if ($purchase->isDraft()) {
            return $user->hasPermissionTo('purchase.draft')
                || $user->hasPermissionTo('purchase.confirm')
                || $user->hasPermissionTo('purchase.update');
        }

        return $user->hasPermissionTo('purchase.update');
    }

    /**
     * تحديد من يستطيع حذف الفاتورة (Soft Delete)
     */
    public function delete(User $user, Purchase $purchase): bool
    {
        return $user->hasPermissionTo('purchase.delete');
    }
}