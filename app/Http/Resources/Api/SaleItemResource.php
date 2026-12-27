<?php

namespace App\Http\Resources\Api;

use App\Services\Sales\SellingPriceResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaleItemResource extends JsonResource
{
    /**
     * تحويل مصفوفة سطور المبيعات إلى تنسيق JSON متناسق لبناء جدول الأصناف في الفاتورة المطبوعة والشاشات
     */
    public function toArray(Request $request): array
    {
        $allocationsLoaded = $this->relationLoaded('batchAllocations');
        $firstAllocation = $allocationsLoaded ? $this->batchAllocations->first() : null;

        $batchNumber = $this->batch_number ?? $firstAllocation?->batch_number;
        $expiryDate = $this->expiry_date ?? $firstAllocation?->expiry_date;

        // أسعار الوحدات البديلة عند تعديل الفاتورة بنفس سعر المستخدم في شاشة البيع
        $pricedUser = $request->user()?->scopedPriceListId() ? $request->user() : null;
        if ($pricedUser) {
            $this->item?->units?->loadMissing('prices');
        }

        return [
            'id'                  => $this->id,
            'sale_id'             => $this->sale_id,
            'item_id'             => $this->item_id,
            'item_name'           => $this->item->name ?? null,
            'item_code'           => $this->item->code ?? null,
            'print_code'          => $this->item?->relationLoaded('barcodes') ? $this->printCode() : null,
            'item_type'           => $this->item->item_type ?? null,
            'uses_batch_tracking' => $this->item ? $this->item->usesBatchTracking() : false,

            'item_unit_id'        => $this->item_unit_id,
            'unit_name'           => $this->itemUnit?->unit?->name ?? null,

            // بيانات التشغيلة وتوزيعات الصرف/المرتجع (Batch & FEFO Allocations)
            'item_batch_id'       => $this->item_batch_id,
            'batch_number'        => $batchNumber,
            'expiry_date'         => $expiryDate ? Carbon::parse($expiryDate)->format('Y-m-d') : null,
            'batch_allocations'   => $this->when($allocationsLoaded, function () {
                return $this->batchAllocations->map(function ($allocation) {
                    return [
                        'id'            => $allocation->id,
                        'item_batch_id' => $allocation->item_batch_id,
                        'batch_number'  => $allocation->batch_number,
                        'expiry_date'   => $allocation->expiry_date
                            ? Carbon::parse($allocation->expiry_date)->format('Y-m-d')
                            : null,
                        'quantity'      => (float) $allocation->quantity,
                        'unit_factor'   => (float) $allocation->unit_factor,
                        'base_quantity' => (float) $allocation->base_quantity,
                    ];
                })->values();
            }),

            'quantity'            => (float) $this->quantity,
            'unit_price'          => (float) $this->unit_price,
            'price_type'          => $this->price_type ?? 'default',
            'subtotal'            => (float) $this->subtotal,
            'discount_amount'     => (float) $this->discount_amount,
            'grand_total'         => (float) $this->grand_total,

            // الأرصدة والوحدات المتاحة ديناميكياً لتحديث واجهة الكاشير التفاعلية
            'current_stock'       => (float) ($this->item?->stocks?->where('store_id', $this->sale?->store_id)->first()?->current_quantity ?? 0),
            'available_units'     => $this->item?->units?->map(function ($itemUnit) use ($pricedUser) {
                return [
                    'id'                => $itemUnit->id,
                    'unit_id'           => $itemUnit->unit_id,
                    'unit_name'         => $itemUnit->unit?->name,
                    'conversion_factor' => (float) $itemUnit->conversion_factor,
                    'price'             => $pricedUser
                        ? app(SellingPriceResolver::class)->resolveForUser($itemUnit, $pricedUser)
                        : (float) $itemUnit->price,
                ];
            }) ?? [],
        ];
    }
}