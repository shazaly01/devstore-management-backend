<?php

namespace App\Http\Resources\Api;

use App\Models\Setting;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ItemBatchResource extends JsonResource
{
    /**
     * تحويل بيانات تشغيلة الصنف (Batch) وتاريخ صلاحيتها إلى JSON للواجهة الأمامية
     */
    public function toArray(Request $request): array
    {
        $warningDays = (int) Setting::get('inventory_expiry_warning_days', 90);
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);

        $isExpired = $this->isExpired();
        $daysUntilExpiry = $this->daysUntilExpiry();
        $expiryStatus = $this->getExpiryStatus($warningDays);
        $currentQty = (float) $this->current_quantity;

        $isSellable = (bool) $this->is_active
            && $currentQty > 0.0001
            && (!$blockExpired || !$isExpired);

        $statusLabels = [
            'valid'         => 'صالح',
            'expiring_soon' => 'قريب الانتهاء',
            'expired'       => 'منتهي الصلاحية',
        ];

        return [
            'id'                => $this->id,
            'item_id'           => $this->item_id,
            'item_name'         => $this->whenLoaded('item', fn () => $this->item?->name),
            'base_unit_name'    => $this->whenLoaded('item', fn () => $this->item?->baseUnit?->name),

            'store_id'          => $this->store_id,
            'store_name'        => $this->whenLoaded('store', fn () => $this->store?->name),

            'supplier_id'       => $this->supplier_id,
            'supplier_name'     => $this->whenLoaded('supplier', fn () => $this->supplier?->name),

            'batch_number'      => $this->batch_number,
            'expiry_date'       => $this->expiry_date ? Carbon::parse($this->expiry_date)->format('Y-m-d') : null,
            'days_until_expiry' => $daysUntilExpiry,
            'is_expired'        => $isExpired,
            'expiry_status'     => $expiryStatus,
            'expiry_status_lbl' => $statusLabels[$expiryStatus] ?? $expiryStatus,

            'current_quantity'  => $currentQty,
            ...$this->buildBatchDisplayFields($currentQty),
            'unit_cost'         => (float) $this->unit_cost,
            'total_cost_value'  => round($currentQty * (float) $this->unit_cost, 2),

            'is_active'         => (bool) $this->is_active,
            'is_sellable'       => $isSellable,
            'notes'             => $this->notes,
            'created_at'        => $this->created_at?->format('Y-m-d H:i:s'),

            // تفكيك الكمية المتاحة في هذه التشغيلة على وحدات الصنف في حال تحميلها مسبقاً
            'units_breakdown'   => $this->when(
                $this->relationLoaded('item') && $this->item && $this->item->relationLoaded('units'),
                function () use ($currentQty) {
                    return $this->item->units->map(function ($itemUnit) use ($currentQty) {
                        $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);

                        return [
                            'item_unit_id'      => $itemUnit->id,
                            'unit_id'           => $itemUnit->unit_id,
                            'unit_name'         => $itemUnit->unit?->name,
                            'conversion_factor' => $factor,
                            'quantity'          => round($currentQty / $factor, 4),
                            'price'             => (float) $itemUnit->price,
                        ];
                    })->values();
                }
            ),
        ];
    }

    /**
     * حقول عرض كمية التشغيلة المتكيفة مع وضع المخزن (جملة فقط أو عادي)
     *
     * @return array<string, mixed>
     */
    protected function buildBatchDisplayFields(float $currentQty): array
    {
        if (!$this->relationLoaded('item') || !$this->item || !$this->relationLoaded('store') || !$this->store) {
            return [];
        }

        $display = app(StoreUnitPolicyService::class)->formatQuantityForStore(
            $this->store,
            $this->item,
            $currentQty
        );

        return [
            'store_wholesale_only'  => (bool) $this->store->wholesale_only,
            'display_quantity'      => $display['quantity'],
            'display_unit_name'     => $display['unit_name'],
            'display_factor'        => $display['factor'],
            'display_is_fractional' => $display['is_fractional'],
            'display_label'         => $display['label'],
        ];
    }
}