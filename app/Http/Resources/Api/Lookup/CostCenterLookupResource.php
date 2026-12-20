<?php

namespace App\Http\Resources\Api\Lookup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CostCenterLookupResource extends JsonResource
{
    /**
     * بيانات مركز التكلفة التشغيلية لقوائم الاختيار في المستندات اليومية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'parent_id'      => $this->parent_id,
            'code'           => $this->code,
            'name'           => $this->name,
            'is_active'      => (bool) $this->is_active,
            'children_count' => $this->whenCounted('children'),
        ];
    }
}
