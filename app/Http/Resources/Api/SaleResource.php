<?php

namespace App\Http\Resources\Api;

use App\Models\Sale;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaleResource extends JsonResource
{
    /**
     * تحويل بيانات رأس فاتورة المبيعات مع تضمين السطور التابعة لها ورابط الـ PDF وهاتف العميل
     */
    public function toArray(Request $request): array
    {
        $paymentTypeLabels = [
            'cash'   => 'نقدي',
            'card'   => 'شبكة / دفع إلكتروني',
            'credit' => 'آجل / ذمم',
        ];

        $grandTotal = (float) $this->grand_total;

        // الفواتير القديمة لا تملك مبالغ مفصلة؛ تُقرأ وفق طريقة الدفع المسجلة دون تعديل قاعدة البيانات.
        if ($this->cash_amount !== null || $this->bank_amount !== null) {
            $cashAmount = (float) ($this->cash_amount ?? 0);
            $bankAmount = (float) ($this->bank_amount ?? 0);
        } else {
            $cashAmount = $this->payment_type === 'cash' ? $grandTotal : 0.0;
            $bankAmount = $this->payment_type === 'card' ? $grandTotal : 0.0;
        }

        $remainingAmount = round(max(0.0, $grandTotal - $cashAmount - $bankAmount), 2);

        $paymentParts = [];
        if ($cashAmount > 0) {
            $paymentParts[] = 'نقدي';
        }
        if ($bankAmount > 0) {
            $paymentParts[] = 'بنكي';
        }
        if ($remainingAmount > 0) {
            $paymentParts[] = 'آجل';
        }

        // أكواد الأصناف تُحمّل فقط للفواتير المعلّمة بالباركود، فلا يزيد أي استعلام على غيرها
        if ($this->print_item_codes && $this->resource->relationLoaded('items')) {
            $this->items->loadMissing('item.barcodes');
        }

        $paymentSummaryLabel = !empty($paymentParts)
            ? implode(' + ', $paymentParts)
            : ($paymentTypeLabels[$this->payment_type] ?? $this->payment_type);

        return [
            'id'                  => $this->id,
            'uuid'                => $this->uuid,
            'pdf_url'             => $this->pdf_url,
            'invoice_type'        => $this->invoice_type,
            'invoice_type_lbl'    => $this->invoice_type === 'sale' ? 'فاتورة مبيعات' : 'مردودات مبيعات',
            'status'              => $this->status ?? Sale::STATUS_CONFIRMED,
            'status_lbl'          => ($this->status ?? Sale::STATUS_CONFIRMED) === Sale::STATUS_DRAFT ? 'مسودة' : 'مؤكدة',
            'source'              => $this->source ?? Sale::SOURCE_WEB,
            'confirmed_by'        => $this->confirmed_by,
            'confirmed_by_name'   => $this->whenLoaded('confirmer', fn () => $this->confirmer?->full_name ?? $this->confirmer?->username),
            'confirmed_at'        => $this->confirmed_at ? $this->confirmed_at->format('Y-m-d H:i:s') : null,
            'invoice_sequence'    => $this->invoice_sequence,
            'invoice_number'      => $this->invoice_number,
            'parent_id'           => $this->parent_id,
            'parent_number'       => $this->parentInvoice->invoice_number ?? null,

            // روابط الحسابات والقنوات اللوجستية والمالية
            'store_id'            => $this->store_id,
            'store_name'          => $this->store->name ?? null,

            // إعدادات الفاتورة الحرارية: ترويسة مخزن الفاتورة، والباركود بدل اسم الصنف
            'store_thermal_header_enabled' => (bool) ($this->store?->thermal_header_enabled ?? true),
            'print_item_codes'    => (bool) $this->print_item_codes,

            'cost_center_id'      => $this->cost_center_id,
            'cost_center_name'    => $this->whenLoaded('costCenter', fn () => $this->costCenter?->name),

            'treasury_id'         => $this->treasury_id,
            'treasury_name'       => $this->treasury->name ?? null,

            'bank_id'             => $this->bank_id,
            'bank_name'           => $this->bank->name ?? null,

            'customer_id'               => $this->customer_id,
            'customer_name'             => $this->customer->name ?? null,
            'customer_name_text'        => $this->customer_name_text,
            'customer_phone'            => $this->customer->phone ?? null,

            'sales_representative_id'        => $this->sales_representative_id,
            'sales_representative_name'      => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative?->name),
            'sales_representative_code'      => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative?->code),
            'sales_commission_rate'          => $this->sales_commission_rate !== null ? (float) $this->sales_commission_rate : null,
            'sales_commission_amount'        => (float) ($this->sales_commission_amount ?? 0),
            'collection_representative_id'   => $this->collection_representative_id,
            'collection_representative_name' => $this->whenLoaded('collectionRepresentative', fn () => $this->collectionRepresentative?->name),
            'collection_representative_code' => $this->whenLoaded('collectionRepresentative', fn () => $this->collectionRepresentative?->code),
            'commission_rate'                => $this->commission_rate !== null ? (float) $this->commission_rate : null,
            'commission_amount'              => (float) ($this->commission_amount ?? 0),
            'total_commission_amount'        => round((float) ($this->sales_commission_amount ?? 0) + (float) ($this->commission_amount ?? 0), 2),

            'user_id'             => $this->user_id,
            'user_name'           => $this->user?->full_name ?? $this->user?->username,

            // البيانات المالية والزمنية للفاتورة
            'invoice_date'        => $this->invoice_date ? $this->invoice_date->format('Y-m-d H:i:s') : null,
            'payment_type'        => $this->payment_type,
            'payment_type_lbl'    => $paymentTypeLabels[$this->payment_type] ?? $this->payment_type,
            'payment_summary_lbl' => $paymentSummaryLabel,
            'cash_amount'         => $cashAmount,
            'bank_amount'         => $bankAmount,
            'remaining_amount'    => $remainingAmount,

            'subtotal'            => (float) $this->subtotal,
            'discount_amount'     => (float) $this->discount_amount,
            'tax_amount'          => (float) $this->tax_amount,
            'grand_total'         => $grandTotal,
            'notes'               => $this->notes,

            // تحميل سطور تفاصيل الفاتورة تلقائياً عبر ريسورس السطور
            'items'               => SaleItemResource::collection($this->whenLoaded('items')),

            // جدول الأقساط المجدولة للفاتورة (يُضمّن فقط عند تحميل العلاقة)
            'installments'        => SaleInstallmentResource::collection($this->whenLoaded('installments')),
        ];
    }
}