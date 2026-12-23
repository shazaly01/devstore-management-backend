<?php

namespace App\Http\Resources\Api\RepPortal;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * قسط فاتورة كما يظهر للمندوب داخل بطاقة العميل
 */
class RepInstallmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => (int) $this->id,
            'installment_number' => (int) $this->installment_number,
            'label'              => $this->label,
            'due_date'           => $this->due_date?->format('Y-m-d'),
            'amount'             => round((float) $this->amount, 2),
            'paid_amount'        => round((float) $this->paid_amount, 2),
            'remaining_amount'   => round((float) $this->remaining_amount, 2),
            'status'             => (string) $this->status,
            'status_label'       => $this->status_label,
            'is_overdue'         => (bool) $this->is_overdue,
            'overdue_days'       => (int) $this->overdue_days,
        ];
    }
}
