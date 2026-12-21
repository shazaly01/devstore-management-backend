<?php

namespace App\Http\Requests\Payroll;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePayrollRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('payroll', Employee::class);
    }

    public function rules(): array
    {
        return [
            'period'             => [
                'required',
                'date_format:Y-m',
                Rule::unique('payroll_runs', 'period')->whereNull('deleted_at'),
            ],
            'run_date'           => ['required', 'date'],
            'notes'              => ['nullable', 'string', 'max:1000'],
            'lines'              => ['required', 'array', 'min:1'],
            'lines.*.employee_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('employees', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'lines.*.amount'     => ['required', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'period.unique'               => 'تم ترحيل رواتب هذا الشهر مسبقاً. ألغِ الترحيل السابق أولاً إن أردت إعادة ترحيله.',
            'period.date_format'          => 'صيغة الشهر غير صحيحة.',
            'lines.required'              => 'لا يوجد موظفون للترحيل.',
            'lines.*.employee_id.exists'  => 'أحد الموظفين غير موجود أو غير نشط.',
            'lines.*.employee_id.distinct' => 'لا يمكن تكرار الموظف نفسه في الترحيل.',
            'lines.*.amount.min'          => 'لا يمكن أن يكون الراتب سالباً.',
        ];
    }

    public function attributes(): array
    {
        return [
            'period'   => 'الشهر',
            'run_date' => 'تاريخ الترحيل',
            'notes'    => 'الملاحظات',
        ];
    }
}
