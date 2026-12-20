<?php

namespace App\Http\Resources\Api\Lookup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SalesRepresentativeLookupResource extends JsonResource
{
    /**
     * بيانات مندوب المبيعات التشغيلية لقوائم الاختيار ومعاينة العمولات بدون أرصدة أو حسابات مالية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                    => $this->id,
            'code'                  => $this->code,
            'name'                  => $this->name,
            'display_label'         => trim($this->code ? "{$this->code} - {$this->name}" : $this->name),
            'territory'             => $this->territory,
            'commission_rate'       => (float) $this->commission_rate,
            'sales_commission_rate' => (float) ($this->sales_commission_rate ?? 0),
            'is_active'             => (bool) $this->is_active,
        ];
    }
}
