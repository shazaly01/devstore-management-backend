<?php

namespace App\Http\Resources\Api\Lookup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerLookupResource extends JsonResource
{
    /**
     * بيانات العميل التشغيلية لشاشة المبيعات بدون أرصدة أو حدود ائتمانية أو تفاصيل الحساب المالي
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                      => $this->id,
            'name'                    => $this->name,
            'phone'                   => $this->phone,
            'display_label'           => $this->phone ? "{$this->name} - {$this->phone}" : $this->name,
            'price_list_id'           => $this->price_list_id,
            'sales_representative_id' => $this->sales_representative_id,

            // اسم الموظف المرتبط بهذا العميل (إن وجد) لتوضيح أن الآجل سيُخصم من راتبه، بدون راتب أو رصيد
            'employee_name'           => $this->whenLoaded('employee', fn () => $this->employee?->name),

            'sales_representative'    => $this->whenLoaded('salesRepresentative', function () {
                return $this->salesRepresentative ? [
                    'id'        => $this->salesRepresentative->id,
                    'code'      => $this->salesRepresentative->code,
                    'name'      => $this->salesRepresentative->name,
                    'territory' => $this->salesRepresentative->territory,
                    'is_active' => (bool) $this->salesRepresentative->is_active,
                ] : null;
            }),

            'price_list'              => $this->whenLoaded('priceList', function () {
                return $this->priceList ? [
                    'id'         => $this->priceList->id,
                    'name'       => $this->priceList->name,
                    'is_default' => $this->priceList->is_default,
                ] : null;
            }),
        ];
    }
}
