<?php

namespace App\Http\Resources\Api\Lookup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryLookupResource extends JsonResource
{
    /**
     * بيانات التصنيفات التشغيلية لكتالوج البيع السريع وقوائم الاختيار
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'parent_id' => $this->parent_id,
            'name'      => $this->name,
            'path'      => $this->path,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
