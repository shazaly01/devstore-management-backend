<?php

namespace App\Http\Requests\Employee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');
        return $employee && $this->user()->can('update', $employee);
    }

    protected function prepareForValidation(): void
    {
        EmployeeCostCenterRule::prepare($this);
    }

    public function rules(): array
    {
        $employee = $this->route('employee');
        $employeeId = $employee ? $employee->id : null;

        return [
            'name'                 => ['required', 'string', 'max:255'],
            'phone'                => ['nullable', 'string', 'max:20'],
            'email'                => ['nullable', 'email', 'max:255', Rule::unique('employees', 'email')->ignore($employeeId)->whereNull('deleted_at')],
            'national_id'          => ['nullable', 'string', 'max:50', Rule::unique('employees', 'national_id')->ignore($employeeId)],
            'job_title'            => ['nullable', 'string', 'max:100'],
            'basic_salary'         => ['nullable', 'numeric', 'min:0'],
            'hire_date'            => ['nullable', 'date'],
            'cost_center_id'       => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'opening_balance'      => ['nullable', 'numeric', 'min:0'],
            'opening_balance_side' => ['nullable', Rule::in(['credit', 'debit'])],
            'is_active'            => ['sometimes', 'boolean'],
            'notes'                => ['nullable', 'string', 'max:1000'],

            // الشراء على حساب الموظف: ربط عميل موجود أو إنشاء عميل تلقائياً باسم الموظف
            'customer_id'            => [
                'nullable',
                'integer',
                Rule::exists('customers', 'id')->whereNull('deleted_at'),
                Rule::unique('employees', 'customer_id')->ignore($employeeId)->whereNull('deleted_at'),
            ],
            'create_customer'        => ['sometimes', 'boolean'],
            'customer_price_list_id' => ['nullable', 'integer', Rule::exists('price_lists', 'id')->whereNull('deleted_at')],
        ];
    }

    public function messages(): array
    {
        return [
            'customer_id.unique' => 'هذا العميل مرتبط بموظف آخر؛ اختر عميلاً مختلفاً.',
            'customer_id.exists' => 'العميل المختار غير موجود.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                EmployeeCostCenterRule::validate($validator, $this->input('cost_center_id'));
            },
        ];
    }

    /**
     * الرصيد الافتتاحي الموقّع: موجب = له (دائن)، سالب = عليه (مدين/سلفة)
     */
    public function signedOpeningBalance(): ?float
    {
        if (!$this->has('opening_balance') || $this->input('opening_balance') === null || $this->input('opening_balance') === '') {
            return null;
        }

        $amount = round(abs((float) $this->input('opening_balance')), 2);

        return $this->input('opening_balance_side') === 'debit' ? -$amount : $amount;
    }

    public function attributes(): array
    {
        return array_merge(EmployeeCostCenterRule::attributes(), [
            'customer_id'            => 'العميل المرتبط للمشتريات',
            'create_customer'        => 'إنشاء عميل للمشتريات',
            'customer_price_list_id' => 'قائمة أسعار الموظف',
        ]);
    }
}
