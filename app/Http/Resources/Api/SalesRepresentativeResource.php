<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SalesRepresentativeResource extends JsonResource
{
    /**
     * تحويل بيانات مندوب المبيعات إلى JSON للواجهات الأمامية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'code'            => $this->code,
            'name'            => $this->name,
            'display_label'   => trim($this->code ? "{$this->code} - {$this->name}" : $this->name),
            'phone'           => $this->phone,
            'email'           => $this->email,
            'territory'             => $this->territory,
            'commission_rate'       => (float) $this->commission_rate,
            'sales_commission_rate' => (float) ($this->sales_commission_rate ?? 0),
            'account_id'            => $this->account_id,
            'opening_balance' => (float) $this->opening_balance,
            'current_balance' => (float) $this->current_balance,
            'is_active'       => (bool) $this->is_active,
            'notes'           => $this->notes,
            'customers_count' => $this->whenCounted('customers'),
            'account'         => $this->whenLoaded('account', function () {
                return [
                    'id'              => $this->account->id,
                    'name'            => $this->account->name,
                    'code'            => $this->account->code,
                    'type'            => $this->account->type,
                    'current_balance' => (float) $this->account->current_balance,
                ];
            }),
            'created_at'      => $this->created_at?->toIso8601String(),
            'updated_at'      => $this->updated_at?->toIso8601String(),
        ];
    }
}
