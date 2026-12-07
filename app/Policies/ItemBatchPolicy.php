<?php

namespace App\Policies;

use App\Models\ItemBatch;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ItemBatchPolicy
{
    use HandlesAuthorization;

    /**
     * التحقق من صلاحية استعراض قائمة التشغيلات وتنبيهات انتهاء الصلاحية
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('batch.view');
    }

    /**
     * التحقق من صلاحية عرض تفاصيل تشغيلة محددة
     */
    public function view(User $user, ItemBatch $itemBatch): bool
    {
        return $user->hasPermissionTo('batch.view');
    }

    /**
     * التحقق من صلاحية تحديث الحالة الإدارية لتشغيلة قائمة
     */
    public function update(User $user, ItemBatch $itemBatch): bool
    {
        return $user->hasPermissionTo('item.update');
    }
}