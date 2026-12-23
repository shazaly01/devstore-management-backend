<?php

namespace App\Services\Sales;

use App\Models\ItemUnit;

/**
 * المصدر الموحد لسعر بيع وحدة الصنف لعميل معين في المسودات المبنية في الخادم
 * (بوت الواتساب وتطبيق المندوب): سعر قائمة أسعار العميل أولاً، ثم سعر الوحدة الافتراضي،
 * ثم أول سعر موجب في أي قائمة. يتطلب تحميل علاقة prices على الوحدة مسبقاً.
 */
class SellingPriceResolver
{
    public function resolve(ItemUnit $itemUnit, ?int $priceListId): float
    {
        $prices = $itemUnit->relationLoaded('prices') ? $itemUnit->prices : $itemUnit->prices()->get();

        if ($priceListId) {
            $listPrice = $prices->first(fn ($p) => (int) $p->price_list_id === $priceListId && (float) $p->price > 0);
            if ($listPrice) {
                return round((float) $listPrice->price, 2);
            }
        }

        if ((float) ($itemUnit->price ?? 0) > 0) {
            return round((float) $itemUnit->price, 2);
        }

        $fallbackPrice = $prices->first(fn ($p) => (float) $p->price > 0);

        return $fallbackPrice ? round((float) $fallbackPrice->price, 2) : 0.0;
    }
}
