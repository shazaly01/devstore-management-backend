<?php

namespace App\Http\Requests\Installment;

use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CollectInstallmentRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتحصيل القسط عبر الـ Policy
     */
    public function authorize(): bool
    {
        $installment = $this->route('installment');

        return $this->user()->can('collect', $installment ?? SaleInstallment::class);
    }

    /**
     * تثبيت الخزينة والبنك تلقائياً لموظف الفرع المقيّد بهما عند التحصيل
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();
        if (!$user) {
            return;
        }

        $overrides = [];

        if ($user->scopedTreasuryId() && ($this->input('payment_method') === 'cash' || $this->filled('treasury_id'))) {
            $overrides['treasury_id'] = $user->scopedTreasuryId();
        }

        if ($user->scopedBankId() && ($this->input('payment_method') === 'bank' || $this->filled('bank_id'))) {
            $overrides['bank_id'] = $user->scopedBankId();
        }

        if (!empty($overrides)) {
            $this->merge($overrides);
        }
    }

    /**
     * قواعد التحقق الصارمة لعملية تحصيل القسط وتوليد سند القبض المرتبط به
     */
    public function rules(): array
    {
        return [
            'payment_method'    => ['required', Rule::in(['cash', 'bank'])],
            'treasury_id'       => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('payment_method') === 'cash'),
                'exists:treasuries,id',
            ],
            'bank_id'           => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('payment_method') === 'bank'),
                'exists:banks,id',
            ],
            'amount'            => ['required', 'numeric', 'gt:0'],
            'payment_date'      => ['required', 'date'],
            'distribute_excess'       => ['sometimes', 'nullable', 'boolean'],
            'sales_representative_id' => ['nullable', 'integer', Rule::exists('sales_representatives', 'id')->whereNull('deleted_at')],
            'notes'                   => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * التحقق المتقدم من تفعيل النظام وحالة القسط وحدود المبلغ القابل للتحصيل
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (!Setting::get('sales_enable_installments', false)) {
                $validator->errors()->add(
                    'installment',
                    'نظام جدولة الأقساط وتحصيل السدادات غير مفعّل حالياً في إعدادات النظام.'
                );
                return;
            }

            if ($this->filled('sales_representative_id') && Setting::get('sales_enable_representatives', false)) {
                $rep = SalesRepresentative::find($this->input('sales_representative_id'));
                if ($rep && !$rep->is_active) {
                    $validator->errors()->add('sales_representative_id', 'مندوب المبيعات المحدد غير مفعل حالياً.');
                }
            }

            /** @var SaleInstallment|null $installment */
            $installment = $this->route('installment');
            if (!$installment) {
                return;
            }

            $user = $this->user();
            $sale = $installment->relationLoaded('sale') ? $installment->sale : $installment->sale()->first();
            if ($user && $sale) {
                if ($user->scopedCostCenterId() && (int) $sale->cost_center_id !== $user->scopedCostCenterId()) {
                    $validator->errors()->add('installment', 'لا يمكنك تحصيل قسط تابع لمركز تكلفة آخر.');
                    return;
                }
                if ($user->scopedStoreId() && (int) $sale->store_id !== $user->scopedStoreId()) {
                    $validator->errors()->add('installment', 'لا يمكنك تحصيل قسط تابع لمخزن آخر.');
                    return;
                }
            }

            $payableStatuses = [
                SaleInstallment::STATUS_PENDING,
                SaleInstallment::STATUS_PARTIAL,
            ];

            if (!in_array($installment->status, $payableStatuses, true) || (float) $installment->remaining_amount <= 0.009) {
                $validator->errors()->add(
                    'installment',
                    'هذا القسط مسدّد بالكامل أو ملغي ولا يمكن تحصيل مبالغ إضافية عليه.'
                );
                return;
            }

            $amountInput = $this->input('amount');
            if (!is_numeric($amountInput)) {
                return;
            }

            $amount = round((float) $amountInput, 2);
            $installmentRemaining = round((float) $installment->remaining_amount, 2);
            $distributeExcess = filter_var($this->input('distribute_excess', false), FILTER_VALIDATE_BOOLEAN);

            if (!$distributeExcess) {
                if (($amount - $installmentRemaining) > 0.01) {
                    $validator->errors()->add(
                        'amount',
                        "المبلغ المدخل ({$amount}) يتجاوز المتبقي من هذا القسط ({$installmentRemaining}). فعّل خيار توزيع الفائض إذا أردت تغطية الأقساط التالية."
                    );
                }
                return;
            }

            $scopeCostCenterId = $sale?->cost_center_id ? (int) $sale->cost_center_id : null;
            $totalCustomerRemaining = round((float) SaleInstallment::where('customer_id', $installment->customer_id)
                ->when($scopeCostCenterId, fn ($q) => $q->whereHas('sale', fn ($sq) => $sq->where('cost_center_id', $scopeCostCenterId)))
                ->unpaid()
                ->sum('remaining_amount'), 2);

            if (($amount - $totalCustomerRemaining) > 0.01) {
                $validator->errors()->add(
                    'amount',
                    "المبلغ المدخل ({$amount}) يتجاوز إجمالي الأقساط المستحقة على العميل ({$totalCustomerRemaining})."
                );
            }
        });
    }

    /**
     * تخصيص أسماء الحقول لرسائل الخطأ العربية الواضحة
     */
    public function attributes(): array
    {
        return [
            'payment_method'    => 'طريقة التحصيل',
            'treasury_id'       => 'الخزينة المالية المستلمة',
            'bank_id'           => 'الحساب البنكي المستلم',
            'amount'            => 'المبلغ المحصّل',
            'payment_date'      => 'تاريخ التحصيل',
            'distribute_excess'       => 'توزيع الفائض على الأقساط التالية',
            'sales_representative_id' => 'مندوب المبيعات',
            'notes'                   => 'ملاحظات التحصيل',
        ];
    }
}