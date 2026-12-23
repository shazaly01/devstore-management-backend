<?php

namespace App\Http\Resources\Api\RepPortal;

use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ملخص سند قبض (سداد عميل) كما يراه المندوب
 */
class RepVoucherResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // مسودة محذوفة أرشيفياً = ألغاها المحاسب (حذف المندوب لمسودته نهائي)
        $isCancelled = $this->deleted_at !== null;
        $isDraft = !$isCancelled && $this->status === Voucher::STATUS_DRAFT;

        return [
            'id'                   => (int) $this->id,
            'voucher_number'       => (string) $this->voucher_number,
            'voucher_date'         => $this->voucher_date?->format('Y-m-d'),
            'amount'               => round((float) $this->amount, 2),
            'payment_method'       => (string) $this->payment_method,
            'payment_method_label' => $this->payment_method === 'bank' ? 'بنكي / تحويل' : 'نقدي',
            'status'               => (string) ($this->status ?? Voucher::STATUS_CONFIRMED),
            'status_label'         => $isCancelled ? 'ألغاه المحاسب' : ($isDraft ? 'بانتظار التأكيد' : 'مؤكد'),
            'is_cancelled'         => $isCancelled,
            'cancelled_at'         => $isCancelled ? $this->deleted_at?->format('Y-m-d') : null,
            'notes'                => $this->notes,
            'uuid'                 => $this->uuid,
            'source'               => $this->source,
            'target_sale_id'       => $this->target_sale_id,
            'target_sale_number'   => $this->whenLoaded('targetSale', fn () => $this->targetSale?->invoice_number),
            'customer'             => $this->whenLoaded('subLedger', fn () => $this->subLedger ? [
                'id'   => (int) $this->subLedger->id,
                'name' => (string) $this->subLedger->name,
            ] : null),
            // المندوب يعدّل أو يحذف مسوداته المرسلة من التطبيق فقط قبل تأكيد المحاسب
            'can_edit'             => $isDraft && $this->source === Voucher::SOURCE_REP_APP,
        ];
    }
}
