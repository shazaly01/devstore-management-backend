<?php

namespace App\Http\Resources\Api\Lookup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StoreLookupResource extends JsonResource
{
    /**
     * بيانات المخزن التشغيلية الخفيفة لقوائم الاختيار والبحث بدون أي بيانات محاسبية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'is_active'      => (bool) $this->is_active,
            'wholesale_only' => (bool) $this->wholesale_only,
            'default_to_largest_unit' => (bool) $this->default_to_largest_unit,
            'barcode_invoice_enabled' => (bool) $this->barcode_invoice_enabled,
        ];
    }
}
