<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StoreResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'location'       => $this->location,
            'is_active'      => (bool) $this->is_active,
            'wholesale_only' => (bool) $this->wholesale_only,
            'default_to_largest_unit' => (bool) $this->default_to_largest_unit,
            'thermal_header_enabled' => (bool) ($this->thermal_header_enabled ?? true),
            'barcode_invoice_enabled' => (bool) $this->barcode_invoice_enabled,

            // جلب تفاصيل الحساب المالي المرتبط بالمخزن في شجرة الحسابات مباشرة
            'account_id'     => $this->account_id,
            'account'        => new AccountResource($this->whenLoaded('account')),

            // ربط مركز التكلفة الاختياري (null للعملاء القدامى بدون مراكز تكلفة)
            'cost_center_id' => $this->cost_center_id,
            'cost_center'    => new CostCenterResource($this->whenLoaded('costCenter')),

            'created_at'     => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
