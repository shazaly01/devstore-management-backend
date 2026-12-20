<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OpeningStockResource extends JsonResource
{
    /**
     * تحويل بيانات رأس المستند مع دمج سطور الأصناف المحملة
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'opening_number'   => $this->opening_number,
            'store_id'         => $this->store_id,
            'store_name'       => $this->store->name ?? null,
            'opening_date'     => $this->opening_date ? $this->opening_date->format('Y-m-d H:i:s') : null,
            'status'           => $this->status ?? 'confirmed',
            'notes'            => $this->notes,
            'journal_entry_id' => $this->journal_entry_id,
            'journal_entry_no' => $this->journalEntry->entry_number ?? null,
            'user_id'          => $this->user_id,
            'user_name'        => $this->user->full_name ?? $this->user->name ?? null,
            'confirmed_by'      => $this->confirmed_by,
            'confirmed_by_name' => $this->whenLoaded('confirmedBy', fn () => $this->confirmedBy?->full_name ?? $this->confirmedBy?->name),
            'confirmed_at'      => $this->confirmed_at ? $this->confirmed_at->format('Y-m-d H:i:s') : null,
            'items_count'      => $this->whenLoaded('items', fn () => $this->items->count()),
            'total_value'      => $this->whenLoaded('items', fn () => round((float) $this->items->sum('subtotal'), 2)),
            'created_at'       => $this->created_at ? $this->created_at->format('Y-m-d H:i:s') : null,

            // استدعاء مجمّع الأصناف بالـ Namespace الصحيح تماماً لحسم الخطأ
            'items'            => OpeningStockItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
