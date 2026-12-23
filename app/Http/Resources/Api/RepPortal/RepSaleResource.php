<?php

namespace App\Http\Resources\Api\RepPortal;

use App\Models\Sale;
use App\Models\SaleInstallment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ملخص فاتورة مبيعات للمندوب، مع أقساطها ومتبقيها عند تحميلها (الفواتير المفتوحة)
 */
class RepSaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isDraft = $this->status === Sale::STATUS_DRAFT;
        $installmentsLoaded = $this->relationLoaded('installments');
        $openInstallments = $installmentsLoaded
            ? $this->installments->filter(fn (SaleInstallment $i) => in_array($i->status, [SaleInstallment::STATUS_PENDING, SaleInstallment::STATUS_PARTIAL], true)
                && (float) $i->remaining_amount > 0.009)
            : collect();

        return [
            'id'                 => (int) $this->id,
            'invoice_number'     => (string) $this->invoice_number,
            'invoice_type'       => (string) $this->invoice_type,
            'invoice_type_label' => $this->invoice_type === 'return' ? 'مرتجع' : 'فاتورة',
            'invoice_date'       => $this->invoice_date?->format('Y-m-d'),
            'payment_type'       => (string) $this->payment_type,
            'payment_type_label' => match ($this->payment_type) {
                'cash'   => 'نقدي',
                'card'   => 'بطاقة / بنكي',
                'credit' => 'آجل',
                default  => (string) $this->payment_type,
            },
            'grand_total'        => round((float) $this->grand_total, 2),
            'status'             => (string) ($this->status ?? Sale::STATUS_CONFIRMED),
            'status_label'       => $isDraft ? 'بانتظار الاعتماد' : 'معتمدة',
            'source'             => $this->source,

            'remaining_amount' => $this->when($installmentsLoaded, fn () => round((float) $openInstallments->sum('remaining_amount'), 2)),
            'overdue_amount'   => $this->when($installmentsLoaded, fn () => round(
                (float) $openInstallments->filter(fn (SaleInstallment $i) => $i->is_overdue)->sum('remaining_amount'),
                2
            )),
            'next_due_date' => $this->when($installmentsLoaded, fn () => $openInstallments
                ->sortBy('due_date')
                ->first()?->due_date?->format('Y-m-d')),
            // تحصيلات المندوب المعلقة على هذه الفاتورة (تمنع مطالبة العميل مرتين قبل تأكيد المحاسب)
            'pending_collection_amount' => $this->when(
                array_key_exists('pending_collection_amount', $this->resource->getAttributes()),
                fn () => round((float) ($this->pending_collection_amount ?? 0), 2)
            ),
            'installments' => RepInstallmentResource::collection($this->whenLoaded('installments')),

            // حقول مسودات تطبيق المندوب (شاشة طلباتي والتعديل)
            'uuid'     => $this->uuid,
            'notes'    => $this->notes,
            'can_edit' => $isDraft && $this->source === Sale::SOURCE_REP_APP,
            // رابط استعراض الفاتورة العام لمشاركتها مع العميل (للفواتير المعتمدة فقط)
            'pdf_url'  => $isDraft ? null : $this->pdf_url,
            'items_count' => $this->when(
                array_key_exists('items_count', $this->resource->getAttributes()),
                fn () => (int) $this->items_count
            ),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id'    => (int) $this->customer->id,
                'name'  => (string) $this->customer->name,
                'phone' => $this->customer->phone,
            ] : null),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($line) => [
                'item_id'      => (int) $line->item_id,
                'item_unit_id' => (int) $line->item_unit_id,
                'item_name'    => (string) ($line->item?->name ?? ''),
                'unit_name'    => (string) ($line->itemUnit?->unit?->name ?? 'وحدة'),
                'quantity'     => round((float) $line->quantity, 4),
                'unit_price'   => round((float) $line->unit_price, 2),
                'line_total'   => round((float) $line->grand_total, 2),
            ])->values()),
        ];
    }
}
