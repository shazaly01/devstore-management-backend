<?php

namespace App\Http\Resources\Api\Lookup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TreasuryLookupResource extends JsonResource
{
    /**
     * بيانات الخزينة التشغيلية الخفيفة لقوائم الاختيار بدون أرصدة أو تفاصيل محاسبية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'name'      => $this->name,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
