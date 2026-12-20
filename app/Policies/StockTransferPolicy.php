<?php

namespace App\Policies;

use App\Models\StockTransfer;
use App\Models\User;

class StockTransferPolicy
{
    /**
     * تحديد من يستطيع استعراض قائمة سندات التحويل بين المخازن
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('stock_transfer.view');
    }

    /**
     * تحديد من يستطيع عرض تفاصيل سند تحويل مخزني محدد
     */
    public function view(User $user, StockTransfer $stockTransfer): bool
    {
        return $user->hasPermissionTo('stock_transfer.view');
    }

    /**
     * تحديد من يستطيع إنشاء سند تحويل (سواء كمسودة أو مؤكد ومرحّل مباشرة)
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('stock_transfer.draft')
            || $user->hasPermissionTo('stock_transfer.confirm');
    }

    /**
     * صلاحية الحفظ في وضع المسودة فقط (بدون أثر مخزني أو مالي)
     */
    public function createDraft(User $user): bool
    {
        return $user->hasPermissionTo('stock_transfer.draft');
    }

    /**
     * صلاحية إنشاء وترحيل سند تحويل مؤكد مباشرة (مقصورة حصراً على stock_transfer.confirm)
     */
    public function createConfirmed(User $user): bool
    {
        return $user->hasPermissionTo('stock_transfer.confirm');
    }

    /**
     * صلاحية اعتماد وترحيل مسودة تحويل موجودة
     */
    public function confirm(User $user, StockTransfer $stockTransfer): bool
    {
        if (!$stockTransfer->isDraft()) {
            return false;
        }

        return $user->hasPermissionTo('stock_transfer.confirm');
    }

    /**
     * تحديد من يستطيع تعديل سند التحويل بناءً على حالته:
     * - المسودة: يمكن تعديلها بصلاحية المسودة أو الاعتماد أو التعديل.
     * - المؤكد: يقتصر تعديله على من يملك صلاحية التعديل.
     */
    public function update(User $user, StockTransfer $stockTransfer): bool
    {
        if ($stockTransfer->isDraft()) {
            return $user->hasPermissionTo('stock_transfer.draft')
                || $user->hasPermissionTo('stock_transfer.confirm')
                || $user->hasPermissionTo('stock_transfer.update');
        }

        return $user->hasPermissionTo('stock_transfer.update');
    }

    /**
     * تحديد من يستطيع حذف سند التحويل (Soft Delete)
     */
    public function delete(User $user, StockTransfer $stockTransfer): bool
    {
        return $user->hasPermissionTo('stock_transfer.delete');
    }
}
