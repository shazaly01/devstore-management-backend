<?php

namespace App\Http\Resources\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockAdjustmentResource extends JsonResource
{
    /**
     * تحويل مستند التسوية الجردية إلى بنية JSON المفرودة للواجهة الأمامية
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'adjustment_sequence' => $this->adjustment_sequence,
            'adjustment_number'   => $this->adjustment_number,
            'store_id'            => $this->store_id,
            'store_name'          => $this->store->name ?? null,
            'adjustment_date'     => $this->adjustment_date->format('Y-m-d H:i:s'),
            'status'              => $this->status ?? 'confirmed',
            'notes'               => $this->notes,

            // بيانات الموظف المنشئ والمعتمد والروابط الحسابية والمالية
            'user_id'             => $this->user_id,
            'user_name'           => $this->user->full_name ?? $this->user->name ?? null,
            'confirmed_by'        => $this->confirmed_by,
            'confirmed_by_name'   => $this->whenLoaded('confirmedBy', fn () => $this->confirmedBy?->full_name ?? $this->confirmedBy?->name),
            'confirmed_at'        => $this->confirmed_at ? $this->confirmed_at->format('Y-m-d H:i:s') : null,
            'journal_entry_id'    => $this->journal_entry_id,
            'journal_entry_no'    => $this->journalEntry->entry_number ?? null,
            'items_count'         => $this->relationLoaded('items') ? $this->items->count() : null,

            // تفاصيل أسطر الأصناف المتأثرة بالجرد والفروقات الكمية والمالية
            'items'               => $this->items->map(function ($line) {
                $isDraft = ($this->status ?? 'confirmed') === 'draft';
                $unitFactor = (float) ($line->itemUnit?->conversion_factor ?? 1.0);
                if ($unitFactor <= 0) {
                    $unitFactor = 1.0;
                }
                $usesBatch = $line->item ? $line->item->usesBatchTracking() : false;
                $currentBaseStock = (float) ($line->item->stocks->where('store_id', $this->store_id)->first()?->current_quantity ?? 0);
                $batchBaseStock = $line->relationLoaded('batch') && $line->batch
                    ? (float) $line->batch->current_quantity
                    : null;

                // تشغيلة جديدة في المسودة لم تُنشأ بعد، فرصيدها الدفتري صفر وليس رصيد الصنف الكلي
                $isNewDraftBatch = $isDraft && $usesBatch && $line->item_batch_id === null;

                $liveBookQty = $usesBatch && $batchBaseStock !== null
                    ? round($batchBaseStock / $unitFactor, 4)
                    : round(($isNewDraftBatch ? 0.0 : $currentBaseStock) / $unitFactor, 4);

                $snapshotBookQty = $line->snapshot_book_quantity !== null
                    ? (float) $line->snapshot_book_quantity
                    : null;

                $stockChanged = $isDraft
                    && $snapshotBookQty !== null
                    && abs($liveBookQty - $snapshotBookQty) >= 0.0001;

                return [
                    'id'                        => $line->id,
                    'item_id'                   => $line->item_id,
                    'item_name'                 => $line->item->name ?? null,
                    'item_code'                 => $line->item->code ?? null,
                    'uses_batch_tracking'       => $usesBatch,

                    // التعديل المعماري: تمرير معرف مصفوفة وحدات الصنف الجديد
                    'item_unit_id'              => $line->item_unit_id,
                    'unit_name'                 => $line->itemUnit?->unit?->name ?? null,
                    'conversion_factor'         => $unitFactor,

                    // بيانات التشغيلة المستهدفة بالجرد أو الإتلاف
                    'item_batch_id'             => $line->item_batch_id,
                    'batch_number'              => $line->batch_number,
                    'expiry_date'               => $line->expiry_date ? Carbon::parse($line->expiry_date)->format('Y-m-d') : null,
                    'batch_current_quantity'    => $batchBaseStock,

                    // الكميات المحتسبة والكسور ولقطة الجرد
                    'book_quantity'             => (float) $line->book_quantity,
                    'snapshot_book_quantity'    => $snapshotBookQty,
                    'live_book_quantity'        => $liveBookQty,
                    'stock_changed_since_count' => $stockChanged,
                    'counted_at'                => $line->counted_at ? $line->counted_at->format('Y-m-d H:i:s') : null,
                    'physical_quantity'         => (float) $line->physical_quantity,
                    'quantity_difference'       => (float) $line->quantity_difference, // (فعلية - دفترية)
                    'direction'                 => $line->quantity_difference >= 0 ? 'surplus' : 'shortage',
                    'direction_lbl'             => $line->quantity_difference >= 0 ? 'فائض جردي' : 'عجز جردي',

                    // التقييم المالي اللحظي للسطر
                    'unit_cost'                 => (float) $line->unit_cost,
                    'total_line_cost'           => (float) abs($line->quantity_difference * $line->unit_cost),
                    'current_stock'             => $currentBaseStock,

                    // [الحقن المعماري المضاف]: تمرير مصفوفة الوحدات البديلة الكاملة ومعاملات التحويل لمنع تجمد الحسابات بالواجهة
                    'available_units'           => $line->item->units->map(function ($itemUnit) {
                        return [
                            'id'                => $itemUnit->id,
                            'unit_id'           => $itemUnit->unit_id,
                            'unit_name'         => $itemUnit->unit?->name ?? null,
                            'conversion_factor' => (float) $itemUnit->conversion_factor,
                            'cost'              => (float) $itemUnit->cost,
                            'price'             => (float) $itemUnit->price,
                        ];
                    }),
                ];
            })->toArray(),
        ];
    }
}