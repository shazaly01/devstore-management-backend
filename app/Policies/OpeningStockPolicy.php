<?php

namespace App\Policies;

use App\Models\OpeningStock;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class OpeningStockPolicy
{
    use HandlesAuthorization;

    /**
     * التحقق من صلاحية استعراض قائمة مستندات بضاعة أول المدة
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('opening_stock.view', 'api');
    }

    /**
     * التحقق من صلاحية عرض تفاصيل مستند معين
     */
    public function view(User $user, OpeningStock $openingStock): bool
    {
        return $user->hasPermissionTo('opening_stock.view', 'api');
    }

    /**
     * التحقق من صلاحية إنشاء مستند بضاعة أول مدة جديد (مسودة أو مؤكد)
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('opening_stock.create', 'api')
            || $user->hasPermissionTo('opening_stock.draft', 'api')
            || $user->hasPermissionTo('opening_stock.confirm', 'api');
    }

    /**
     * صلاحية إنشاء مسودة بضاعة أول مدة بدون أثر مخزني أو مالي
     */
    public function createDraft(User $user): bool
    {
        return $user->hasPermissionTo('opening_stock.draft', 'api')
            || $user->hasPermissionTo('opening_stock.create', 'api')
            || $user->hasPermissionTo('opening_stock.confirm', 'api');
    }

    /**
     * صلاحية إنشاء وترحيل مستند بضاعة أول مدة مؤكد مباشرة
     */
    public function createConfirmed(User $user): bool
    {
        return $user->hasPermissionTo('opening_stock.create', 'api')
            || $user->hasPermissionTo('opening_stock.confirm', 'api');
    }

    /**
     * صلاحية اعتماد وترحيل مسودة بضاعة أول المدة لتوليد الحركات والقيد المالي
     */
    public function confirm(User $user, OpeningStock $openingStock): bool
    {
        if (!$openingStock->isDraft()) {
            return false;
        }

        return $user->hasPermissionTo('opening_stock.confirm', 'api');
    }

    /**
     * التحقق من صلاحية تعديل المستند بناءً على حالته
     */
    public function update(User $user, OpeningStock $openingStock): bool
    {
        if ($openingStock->isDraft()) {
            return $user->hasPermissionTo('opening_stock.draft', 'api')
                || $user->hasPermissionTo('opening_stock.confirm', 'api')
                || $user->hasPermissionTo('opening_stock.update', 'api');
        }

        return $user->hasPermissionTo('opening_stock.update', 'api');
    }

    /**
     * التحقق من صلاحية الحذف المحمي للمستند
     */
    public function delete(User $user, OpeningStock $openingStock): bool
    {
        if ($openingStock->isDraft()) {
            return $user->hasPermissionTo('opening_stock.delete', 'api')
                || $user->hasPermissionTo('opening_stock.draft', 'api')
                || $user->hasPermissionTo('opening_stock.confirm', 'api');
        }

        return $user->hasPermissionTo('opening_stock.delete', 'api');
    }
}
