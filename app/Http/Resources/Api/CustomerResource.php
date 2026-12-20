<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'phone'           => $this->phone,
            'display_label'   => $this->phone ? "{$this->name} - {$this->phone}" : $this->name,
            'email'           => $this->email,
            'credit_limit'    => $this->credit_limit,
            'opening_balance' => $this->opening_balance,
            'current_balance' => $this->current_balance,
            'account_id'              => $this->account_id,
            'price_list_id'           => $this->price_list_id,
            'sales_representative_id' => $this->sales_representative_id,

            // جلب تفاصيل المندوب الافتراضي المرتبط بالعميل عند تحميل العلاقة
            'sales_representative' => $this->whenLoaded('salesRepresentative', function () {
                return [
                    'id'              => $this->salesRepresentative->id,
                    'code'            => $this->salesRepresentative->code,
                    'name'            => $this->salesRepresentative->name,
                    'territory'             => $this->salesRepresentative->territory,
                    'commission_rate'       => (float) $this->salesRepresentative->commission_rate,
                    'sales_commission_rate' => (float) ($this->salesRepresentative->sales_commission_rate ?? 0),
                    'is_active'             => (bool) $this->salesRepresentative->is_active,
                ];
            }),

            // جلب تفاصيل فئة الأسعار المرتبطة بالعميل في حال تم عمل Eager Loading لها
            'price_list' => $this->whenLoaded('priceList', function () {
                return [
                    'id'         => $this->priceList->id,
                    'name'       => $this->priceList->name,
                    'is_default' => $this->priceList->is_default,
                ];
            }),

            // جلب تفاصيل الحساب المالي المرتبط من الشجرة في حال تم عمل Eager Loading له
            'account' => $this->whenLoaded('account', function () {
                return [
                    'id'              => $this->account->id,
                    'name'            => $this->account->name,
                    'code'            => $this->account->code,
                    'type'            => $this->account->type,
                    'opening_balance' => $this->account->opening_balance,
                    'current_balance' => $this->account->current_balance,
                ];
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}