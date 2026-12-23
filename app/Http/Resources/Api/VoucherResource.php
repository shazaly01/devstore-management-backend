<?php

namespace App\Http\Resources\Api;

use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class VoucherResource extends JsonResource
{
    /**
     * تحويل بيانات السند المالي الموحد إلى JSON المفرود والكامل للواجهة الأمامية للطباعة والعرض
     */
    public function toArray(Request $request): array
    {
        // طريقة النقدية وحساب الصندوق أو البنك التجميعي المقابل
        $fundAccountName = $this->payment_method === 'cash'
            ? ($this->treasury->name ?? $this->fundAccount->name ?? null)
            : ($this->bank->name ?? $this->fundAccount->name ?? null);

        $status = $this->status ?? Voucher::STATUS_CONFIRMED;

        return [
            'id'                 => $this->id,
            'voucher_type'       => $this->voucher_type,
            'voucher_type_lbl'   => $this->voucher_type === 'payment' ? 'سند صرف مالي' : 'سند قبض مالي',
            'status'             => $status,
            'status_lbl'         => $status === Voucher::STATUS_DRAFT ? 'مسودة' : 'مؤكد',
            'source'             => $this->source ?? Voucher::SOURCE_WEB,
            'source_lbl'         => ($this->source ?? Voucher::SOURCE_WEB) === Voucher::SOURCE_REP_APP ? 'تطبيق المندوب' : 'النظام',
            'target_sale_id'     => $this->target_sale_id,
            'target_sale_number' => $this->whenLoaded('targetSale', fn () => $this->targetSale?->invoice_number),
            'voucher_sequence'   => $this->voucher_sequence,
            'voucher_number'     => $this->voucher_number,

            // الحساب المستهدف: يظهر اسم الحساب المساعد الفعلي بدلاً من الاسم التجميعي الإجمالي
            'account_id'         => $this->account_id,
            'account_name'       => $this->subLedger->name ?? $this->account->name ?? null,
            'cost_center_id'            => $this->cost_center_id,
            'cost_center_name'          => $this->whenLoaded('costCenter', fn () => $this->costCenter?->name),
            'sales_representative_id'   => $this->sales_representative_id,
            'sales_representative_name' => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative?->name),
            'sales_representative_code' => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative?->code),
            'commission_rate'           => $this->commission_rate !== null ? (float) $this->commission_rate : null,
            'commission_amount'         => (float) ($this->commission_amount ?? 0),

            // [تعديل جوهري]: تنظيف اسم الكلاس وإرجاع الاسم الصغير للفرونت إند (مثل customer أو sales_representative) لحماية الشروط والأيقونات
            'sub_ledger_type'    => $this->sub_ledger_type ? Str::snake(class_basename($this->sub_ledger_type)) : null,
            'sub_ledger_id'      => $this->sub_ledger_id,
            'sub_ledger_name'    => $this->subLedger->name ?? null,

            // طريقة النقدية والوسيط المالي
            'payment_method'     => $this->payment_method,
            'payment_method_lbl' => $this->payment_method === 'cash' ? 'نقدي' : 'بنكي',
            'fund_account_id'    => $this->fund_account_id,
            'fund_account_name'  => $fundAccountName,

            // الحسابات التحليلية الفرعية لتوثيق الطباعة
            'treasury_id'        => $this->treasury_id,
            'treasury_name'      => $this->treasury->name ?? null,

            'bank_id'            => $this->bank_id,
            'bank_name'          => $this->bank->name ?? null,

            // البيانات المالية والزمنية الصافية
            'amount'                   => (float) $this->amount,
            'voucher_date'             => $this->voucher_date ? $this->voucher_date->format('Y-m-d H:i:s') : null,
            'notes'                    => $this->notes,
            'auto_settle_installments' => (bool) ($this->auto_settle_installments ?? false),

            // روابط منشئ السند ومعتمد السند وقيد اليومية الناتج
            'user_id'            => $this->user_id,
            'user_name'          => $this->user->full_name ?? $this->user->name ?? null,
            'confirmed_by'       => $this->confirmed_by,
            'confirmed_by_name'  => $this->whenLoaded('confirmer', fn () => $this->confirmer?->full_name ?? $this->confirmer?->name),
            'confirmed_at'       => $this->confirmed_at ? $this->confirmed_at->format('Y-m-d H:i:s') : null,
            'journal_entry_id'   => $this->journal_entry_id,
            'journal_entry_no'   => $this->journalEntry->entry_number ?? null,

            // الأقساط التي تم تحصيلها أو تسويتها بموجب هذا السند (تُعرض فقط عند تحميل العلاقة)
            'installment_payments' => $this->whenLoaded('installmentPayments', function () {
                return $this->installmentPayments->map(function ($payment) {
                    return [
                        'id'                  => $payment->id,
                        'sale_installment_id' => $payment->sale_installment_id,
                        'installment_label'   => $payment->installment->label ?? null,
                        'due_date'            => $payment->installment?->due_date?->format('Y-m-d'),
                        'sale_id'             => $payment->sale_id,
                        'invoice_number'      => $payment->sale->invoice_number ?? null,
                        'amount'              => (float) $payment->amount,
                        'payment_date'        => $payment->payment_date?->format('Y-m-d'),
                    ];
                })->values();
            }),
        ];
    }
}