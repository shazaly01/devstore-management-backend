<?php

namespace App\Http\Resources\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockTransferItemResource extends JsonResource
{
    /**
     * تحويل سطر سند التحويل المخزني إلى بنية JSON منظمة للواجهة الأمامية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $fromStoreId = $this->relationLoaded('stockTransfer') && $this->stockTransfer
            ? (int) $this->stockTransfer->from_store_id
            : null;

        $currentStock = null;
        if (
            $fromStoreId
            && $this->relationLoaded('item')
            && $this->item
            && $this->item->relationLoaded('stocks')
        ) {
            $currentStock = (float) ($this->item->stocks->firstWhere('store_id', $fromStoreId)?->current_quantity ?? 0);
        }

        return [
            'id'                  => $this->id,
            'item_id'             => $this->item_id,
            'item_name'           => $this->relationLoaded('item') ? ($this->item?->name ?? null) : null,
            'uses_batch_tracking' => ($this->relationLoaded('item') && $this->item)
                ? $this->item->usesBatchTracking()
                : false,

            'item_unit_id'        => $this->item_unit_id,
            'unit_name'           => ($this->relationLoaded('itemUnit') && $this->itemUnit?->relationLoaded('unit'))
                ? ($this->itemUnit->unit?->name ?? null)
                : null,

            'item_batch_id'       => $this->item_batch_id,
            'batch_number'        => $this->batch_number,
            'expiry_date'         => $this->expiry_date ? Carbon::parse($this->expiry_date)->format('Y-m-d') : null,
            'batch_allocations'   => $this->whenLoaded('batchAllocations', function () {
                return $this->batchAllocations->map(function ($alloc) {
                    return [
                        'id'                 => $alloc->id,
                        'from_item_batch_id' => $alloc->from_item_batch_id,
                        'to_item_batch_id'   => $alloc->to_item_batch_id,
                        'batch_number'       => $alloc->batch_number,
                        'expiry_date'        => $alloc->expiry_date ? Carbon::parse($alloc->expiry_date)->format('Y-m-d') : null,
                        'quantity'           => (float) $alloc->quantity,
                        'unit_factor'        => (float) $alloc->unit_factor,
                        'base_quantity'      => (float) $alloc->base_quantity,
                        'unit_cost'          => (float) $alloc->unit_cost,
                    ];
                })->values()->all();
            }, []),

            'quantity'            => (float) $this->quantity,
            'unit_factor'         => (float) $this->unit_factor,
            'base_quantity'       => (float) $this->base_quantity,
            'unit_cost'           => (float) $this->unit_cost,
            'total_cost'          => (float) $this->total_cost,
            'current_stock'       => $currentStock,

            'available_units'     => ($this->relationLoaded('item') && $this->item && $this->item->relationLoaded('units'))
                ? $this->item->units->map(function ($itemUnit) {
                    return [
                        'id'                => $itemUnit->id,
                        'unit_id'           => $itemUnit->unit_id,
                        'unit_name'         => $itemUnit->relationLoaded('unit') ? ($itemUnit->unit?->name ?? null) : null,
                        'conversion_factor' => (float) $itemUnit->conversion_factor,
                        'cost'              => (float) $itemUnit->cost,
                        'price'             => (float) $itemUnit->price,
                    ];
                })->values()->all()
                : [],
        ];
    }
}
