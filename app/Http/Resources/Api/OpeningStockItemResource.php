<?php

namespace App\Http\Resources\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OpeningStockItemResource extends JsonResource
{
    /**
     * تحويل تفاصيل سطر صنف بضاعة أول المدة إلى مصفوفة خفيفة وآمنة للواجهة
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                     => $this->id,
            'opening_stock_id'       => $this->opening_stock_id,
            'item_id'                => $this->item_id,
            'item_name'              => $this->item->name ?? null,
            'uses_batch_tracking'    => $this->item ? $this->item->usesBatchTracking() : false,

            // التعديل المعماري: تمرير معرف سطر الوحدة في المصفوفة بدلاً من الوحدة المجردة
            'item_unit_id'           => $this->item_unit_id,

            // جلب اسم الوحدة بالعبور الآمن من خلال علاقة المصفوفة الوسيطة الجديدة
            'unit_name'              => $this->itemUnit?->unit?->name ?? null,

            // جلب معامل التحويل كمؤشر مساعد إضافي للفرونت إند عند الحاجة
            'conversion_factor'      => $this->itemUnit?->conversion_factor ? (float) $this->itemUnit->conversion_factor : 1.00,

            // بيانات التشغيلة والصلاحية الاختيارية
            'item_batch_id'          => $this->item_batch_id,
            'batch_number'           => $this->batch_number,
            'expiry_date'            => $this->expiry_date ? Carbon::parse($this->expiry_date)->format('Y-m-d') : null,
            'batch_current_quantity' => $this->whenLoaded('batch', fn () => $this->batch ? (float) $this->batch->current_quantity : null),

            'quantity'               => (float) $this->quantity,
            'unit_cost'              => (float) $this->unit_cost,
            'subtotal'               => (float) $this->subtotal,
            'available_units'        => $this->when(
                $this->item && $this->item->relationLoaded('units'),
                fn () => $this->item->units->map(fn ($itemUnit) => [
                    'id'                => $itemUnit->id,
                    'unit_id'           => $itemUnit->unit_id,
                    'unit_name'         => $itemUnit->unit?->name ?? null,
                    'conversion_factor' => (float) $itemUnit->conversion_factor,
                    'cost'              => (float) $itemUnit->cost,
                    'price'             => (float) $itemUnit->price,
                ])->values()
            ),
        ];
    }
}