<?php

namespace App\Policies;

use App\Models\StockAdjustment;
use App\Models\User;

class StockAdjustmentPolicy
{
    /**
     * تحديد من يستطيع استعراض قائمة مستندات التسوية الجردية
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('stock_adjustment.view');
    }

    /**
     * تحديد من يستطيع عرض تفاصيل مستند تسوية جردية معين
     */
    public function view(User $user, StockAdjustment $adjustment): bool
    {
        return $user->hasPermissionTo('stock_adjustment.view');
    }

    /**
     * تحديد من يستطيع إنشاء مستند تسوية جردية جديد (مسودة أو مؤكد)
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('stock_adjustment.create')
            || $user->hasPermissionTo('stock_adjustment.draft')
            || $user->hasPermissionTo('stock_adjustment.confirm');
    }

    /**
     * صلاحية إنشاء مسودة جرد بدون أثر مخزني أو مالي
     */
    public function createDraft(User $user): bool
    {
        return $user->hasPermissionTo('stock_adjustment.draft')
            || $user->hasPermissionTo('stock_adjustment.create')
            || $user->hasPermissionTo('stock_adjustment.confirm');
    }

    /**
     * صلاحية إنشاء وترحيل مستند تسوية جردية مؤكد مباشرة
     */
    public function createConfirmed(User $user): bool
    {
        return $user->hasPermissionTo('stock_adjustment.create')
            || $user->hasPermissionTo('stock_adjustment.confirm');
    }

    /**
     * صلاحية اعتماد وترحيل مسودة التسوية الجردية لتوليد الحركات والقيد المالي
     */
    public function confirm(User $user, StockAdjustment $adjustment): bool
    {
        if (!$adjustment->isDraft()) {
            return false;
        }

        return $user->hasPermissionTo('stock_adjustment.confirm');
    }

    /**
     * تحديد من يستطيع تعديل مستند تسوية جردية بناءً على حالته
     */
    public function update(User $user, StockAdjustment $adjustment): bool
    {
        if ($adjustment->isDraft()) {
            return $user->hasPermissionTo('stock_adjustment.draft')
                || $user->hasPermissionTo('stock_adjustment.confirm')
                || $user->hasPermissionTo('stock_adjustment.update');
        }

        return $user->hasPermissionTo('stock_adjustment.update');
    }

    /**
     * تحديد من يستطيع حذف وإلغاء مستند التسوية جردياً ومالياً
     */
    public function delete(User $user, StockAdjustment $adjustment): bool
    {
        if ($adjustment->isDraft()) {
            return $user->hasPermissionTo('stock_adjustment.delete')
                || $user->hasPermissionTo('stock_adjustment.draft')
                || $user->hasPermissionTo('stock_adjustment.confirm');
        }

        return $user->hasPermissionTo('stock_adjustment.delete');
    }
}
