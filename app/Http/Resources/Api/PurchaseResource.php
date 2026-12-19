<?php

namespace App\Http\Resources\Api;

use App\Models\Purchase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseResource extends JsonResource
{
    /**
     * تحويل بيانات رأس فاتورة المشتريات مع تضمين الحالة والعملة وسعر الصرف والسطور التابعة لها إلى JSON
     */
    public function toArray(Request $request): array
    {
        // مصفوفة التسميات المحدثة لضمان معالجة خيار الدفع الإلكتروني (card) جذرياً بدون ترقيع
        $paymentTypeLabels = [
            'cash'   => 'نقدي',
            'card'   => 'شبكة / دفع إلكتروني',
            'credit' => 'آجل / ذمم',
        ];

        $status = $this->status ?: Purchase::STATUS_CONFIRMED;

        return [
            'id'                => $this->id,
            'invoice_type'      => $this->invoice_type,
            'invoice_type_lbl'  => $this->invoice_type === 'purchase' ? 'فاتورة مشتريات' : 'مرتجع مشتريات',
            'status'            => $status,
            'status_lbl'        => $status === Purchase::STATUS_DRAFT ? 'مسودة' : 'مؤكدة',
            'is_draft'          => $status === Purchase::STATUS_DRAFT,
            'update_pricing'    => (bool) ($this->update_pricing ?? true),
            'invoice_sequence'  => $this->invoice_sequence,
            'invoice_number'    => $this->invoice_number, // الكود النظيف المنسق (PUR-0001)
            'parent_id'         => $this->parent_id,
            'parent_number'     => $this->parentInvoice->invoice_number ?? null, // رقم الفاتورة الأصلية في حال المرتجع

            // البيانات اللوجستية وروابط الحسابات والمالية المحدثة
            'store_id'          => $this->store_id,
            'store_name'        => $this->store->name ?? null,

            'cost_center_id'    => $this->cost_center_id,
            'cost_center_name'  => $this->whenLoaded('costCenter', fn () => $this->costCenter?->name),

            'treasury_id'       => $this->treasury_id,
            'treasury_name'     => $this->treasury->name ?? null, // اسم الخزنة الصارفة ماليّاً للسيولة النقدية

            'bank_id'           => $this->bank_id,
            'bank_name'         => $this->bank->name ?? null, // اسم الحساب البنكي الصارف للحركة الإلكترونية

            'supplier_id'       => $this->supplier_id,
            'supplier_name'     => $this->supplier->name ?? null, // اسم المورد المستخرج من شجرة الحسابات (الذمم الدائنة)

            'currency_id'       => $this->currency_id,
            'currency_name'     => $this->currency?->name,
            'currency_code'     => $this->currency?->code,
            'exchange_rate'     => $this->exchange_rate !== null ? (float) $this->exchange_rate : null,

            'user_id'           => $this->user_id,
            'user_name'         => $this->user?->full_name ?? $this->user?->username,

            'confirmed_by'      => $this->confirmed_by,
            'confirmed_by_name' => $this->confirmer?->full_name ?? $this->confirmer?->username,
            'confirmed_at'      => $this->confirmed_at ? $this->confirmed_at->format('Y-m-d H:i:s') : null,

            // البيانات المالية والزمنية
            'invoice_date'      => $this->invoice_date ? $this->invoice_date->format('Y-m-d H:i:s') : null,
            'payment_type'      => $this->payment_type,
            'payment_type_lbl'  => $paymentTypeLabels[$this->payment_type] ?? $this->payment_type,

            'subtotal'          => (float) $this->subtotal,
            'discount_amount'   => (float) $this->discount_amount,
            'tax_amount'        => (float) $this->tax_amount,
            'grand_total'       => (float) $this->grand_total,
            'notes'             => $this->notes,

            // تحميل سطور وتفاصيل الفاتورة تلقائياً عبر الريسورس الوسيط عند استدعائه
            'items'             => PurchaseItemResource::collection($this->whenLoaded('items')),
        ];
    }
}