<?php

namespace App\Http\Requests\Payroll;

use App\Models\Employee;
use App\Models\Voucher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PayPayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user->can('payroll', Employee::class)
            && $user->can('createConfirmed', [Voucher::class, 'payment']);
    }

    /**
     * تثبيت الخزينة أو البنك لموظف الفرع المقيّد بها (نفس سلوك سندات الصرف)
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();
        if (!$user) {
            return;
        }

        $overrides = [];

        if ($user->scopedTreasuryId() && $this->input('payment_method') === 'cash') {
            $overrides['treasury_id'] = $user->scopedTreasuryId();
        }

        if ($user->scopedBankId() && $this->input('payment_method') === 'bank') {
            $overrides['bank_id'] = $user->scopedBankId();
        }

        if (!empty($overrides)) {
            $this->merge($overrides);
        }
    }

    public function rules(): array
    {
        return [
            'payment_method'      => ['required', Rule::in(['cash', 'bank'])],
            'treasury_id'         => ['nullable', Rule::requiredIf(fn () => $this->input('payment_method') === 'cash'), 'exists:treasuries,id'],
            'bank_id'             => ['nullable', Rule::requiredIf(fn () => $this->input('payment_method') === 'bank'), 'exists:banks,id'],
            'voucher_date'        => ['required', 'date'],
            'notes'               => ['nullable', 'string', 'max:1000'],
            'items'               => ['required', 'array', 'min:1'],
            'items.*.employee_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('employees', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'items.*.amount'      => ['required', 'numeric', 'gt:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required'               => 'اختر موظفاً واحداً على الأقل للصرف.',
            'items.*.employee_id.exists'   => 'أحد الموظفين غير موجود أو غير نشط.',
            'items.*.employee_id.distinct' => 'لا يمكن تكرار الموظف نفسه في الصرف.',
            'items.*.amount.gt'            => 'مبلغ الصرف يجب أن يكون أكبر من صفر.',
        ];
    }

    public function attributes(): array
    {
        return [
            'payment_method' => 'طريقة الدفع',
            'treasury_id'    => 'الخزينة',
            'bank_id'        => 'البنك',
            'voucher_date'   => 'تاريخ الصرف',
            'notes'          => 'الملاحظات',
        ];
    }
}
