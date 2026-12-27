<?php

namespace App\Policies;

use App\Models\PriceList;
use App\Models\User;

class PriceListPolicy
{
    /**
     * تحديد من يستطيع إضافة فئة سعر جديدة
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('price_list.create');
    }

    /**
     * تحديد من يستطيع تعديل اسم فئة سعر قائمة
     */
    public function update(User $user, PriceList $priceList): bool
    {
        return $user->hasPermissionTo('price_list.update');
    }

    /**
     * تحديد من يستطيع حذف فئة سعر
     */
    public function delete(User $user, PriceList $priceList): bool
    {
        return $user->hasPermissionTo('price_list.delete');
    }
}
