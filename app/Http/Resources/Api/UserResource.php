<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                      => $this->id,
            'full_name'               => $this->full_name,
            'username'                => $this->username,
            'email'                   => $this->email,
            'phone'                   => $this->phone,
            'type'                    => $this->type,
            'store_id'                => $this->store_id,
            'treasury_id'             => $this->treasury_id,
            'bank_id'                 => $this->bank_id,
            'cost_center_id'          => $this->cost_center_id,
            'sales_representative_id' => $this->sales_representative_id,
            'employee_id'             => $this->employee_id,
            'price_list_id'           => $this->price_list_id,
            'stock_control'           => (bool) $this->stock_control,
            'created_at'              => $this->created_at?->toDateTimeString(),

            // تحميل بيانات العلاقات كـ Objects عند طلبها لتفادي استعلامات N+1
            'store'                   => $this->whenLoaded('store'),
            'treasury'                => $this->whenLoaded('treasury'),
            'bank'                    => $this->whenLoaded('bank'),
            'cost_center'             => $this->whenLoaded('costCenter'),
            'sales_representative'    => $this->whenLoaded('salesRepresentative'),
            // الاسم فقط: صلاحية عرض المستخدمين لا تكشف راتب الموظف أو رصيده
            'employee'                => $this->whenLoaded('employee', fn () => $this->employee?->only(['id', 'name'])),
            'roles'                   => RoleResource::collection($this->whenLoaded('roles')),
        ];
    }
}