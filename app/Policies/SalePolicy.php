<?php

namespace App\Policies;

use App\Models\Sale;
use App\Models\User;

class SalePolicy
{
    /**
     * تحديد من يستطيع استعراض قائمة فواتير المبيعات والمرتجع
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('sale.view');
    }

    /**
     * تحديد من يستطيع عرض تفاصيل فاتورة مبيعات معينة
     */
    public function view(User $user, Sale $sale): bool
    {
        return $user->hasPermissionTo('sale.view');
    }

    /**
     * تحديد من يستطيع إنشاء فاتورة مبيعات أو مرتجع جديد (مسودة أو مؤكدة)
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('sale.create')
            || $user->hasPermissionTo('sale.draft')
            || $user->hasPermissionTo('sale.confirm');
    }

    /**
     * صلاحية إنشاء مسودة فاتورة مبيعات بدون أثر مخزني أو مالي
     */
    public function createDraft(User $user): bool
    {
        return $user->hasPermissionTo('sale.draft')
            || $user->hasPermissionTo('sale.create')
            || $user->hasPermissionTo('sale.confirm');
    }

    /**
     * صلاحية إنشاء وترحيل فاتورة مبيعات مؤكدة مباشرة (توافقية كاملة مع sale.create للكاشير القائم)
     */
    public function createConfirmed(User $user): bool
    {
        return $user->hasPermissionTo('sale.create')
            || $user->hasPermissionTo('sale.confirm');
    }

    /**
     * صلاحية اعتماد وترحيل مسودة مبيعات إلى فاتورة مؤكدة
     */
    public function confirm(User $user, Sale $sale): bool
    {
        return $sale->isDraft() && $user->hasPermissionTo('sale.confirm');
    }

    /**
     * تحديد من يستطيع تعديل الفاتورة بناءً على حالتها وصلاحية المستخدم
     */
    public function update(User $user, Sale $sale): bool
    {
        if ($sale->isDraft()) {
            return $user->hasPermissionTo('sale.draft')
                || $user->hasPermissionTo('sale.confirm')
                || $user->hasPermissionTo('sale.update');
        }

        return $user->hasPermissionTo('sale.update');
    }

    /**
     * تحديد من يستطيع حذف الفاتورة (Soft Delete) من النظام
     */
    public function delete(User $user, Sale $sale): bool
    {
        return $user->hasPermissionTo('sale.delete');
    }


    /**
     * إرسال مسودة فاتورة من بوابة المندوب: يشترط ربط المستخدم بمندوب
     */
    public function createAsRepresentative(User $user): bool
    {
        return $user->hasPermissionTo('rep_portal.sale_draft')
            && !empty($user->sales_representative_id);
    }

    /**
     * عرض فاتورة من بوابة المندوب: فواتير مبيعات مندوب المستخدم فقط
     */
    public function viewAsRepresentative(User $user, Sale $sale): bool
    {
        return $user->hasPermissionTo('rep_portal.access')
            && !empty($user->sales_representative_id)
            && (int) $sale->sales_representative_id === (int) $user->sales_representative_id;
    }

    /**
     * تعديل أو حذف مسودة من بوابة المندوب: مسوداته المرسلة من التطبيق فقط وقبل اعتمادها
     */
    public function manageAsRepresentative(User $user, Sale $sale): bool
    {
        return $user->hasPermissionTo('rep_portal.sale_draft')
            && $this->viewAsRepresentative($user, $sale)
            && $sale->isDraft()
            && $sale->source === Sale::SOURCE_REP_APP;
    }

    public function swapRawMaterials(User $user, Sale $sale): bool
    {
        return $user->hasPermissionTo('sale.swap_raw_materials');
    }
}
