<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaleInstallmentResource extends JsonResource
{
    /**
     * تحويل بيانات قسط الفاتورة وحالته الزمنية وسندات تحصيله إلى JSON للواجهة الأمامية
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'sale_id'            => $this->sale_id,
            'invoice_number'     => $this->sale->invoice_number ?? null,
            'invoice_date'       => $this->sale?->invoice_date?->format('Y-m-d'),
            'invoice_grand_total'=> $this->sale ? (float) $this->sale->grand_total : null,
            // تحصيلات مناديب مستهدفة لفاتورة هذا القسط بانتظار اعتماد المحاسب (0 إن لم تُحمَّل)
            'pending_rep_collection_amount' => round((float) ($this->sale?->pending_rep_collection_amount ?? 0), 2),

            'customer_id'        => $this->customer_id,
            'customer_name'      => $this->customer->name ?? null,
            'customer_phone'     => $this->customer->phone ?? null,

            'installment_number' => (int) $this->installment_number,
            'label'              => $this->label,
            'due_date'           => $this->due_date ? $this->due_date->format('Y-m-d') : null,

            'amount'             => (float) $this->amount,
            'paid_amount'        => (float) $this->paid_amount,
            'returned_amount'    => (float) $this->returned_amount,
            'remaining_amount'   => (float) $this->remaining_amount,

            'status'             => $this->status,
            'status_label'       => $this->status_label,
            'is_overdue'         => (bool) $this->is_overdue,
            'overdue_days'       => (int) $this->overdue_days,

            'paid_at'            => $this->paid_at ? $this->paid_at->format('Y-m-d H:i:s') : null,
            'notes'              => $this->notes,

            // تحميل سجل سندات القبض المرتبطة بتسوية هذا القسط عند الطلب
            'payments'           => $this->whenLoaded('payments', function () {
                return $this->payments->map(function ($payment) {
                    return [
                        'id'             => $payment->id,
                        'voucher_id'     => $payment->voucher_id,
                        'voucher_number' => $payment->voucher->voucher_number ?? null,
                        'amount'         => (float) $payment->amount,
                        'payment_date'   => $payment->payment_date?->format('Y-m-d'),
                        'notes'          => $payment->notes,
                    ];
                })->values();
            }),
        ];
    }
}