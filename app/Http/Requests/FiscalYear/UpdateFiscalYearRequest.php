<?php

namespace App\Http\Requests\FiscalYear;

use App\Models\FiscalYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateFiscalYearRequest extends FormRequest
{
    /**
     * تحديد صلاحية تنفيذ الطلب (تُفحص عبر الـ Policy في المتحكم)
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق لتحديث بيانات سنة مالية قائمة
     */
    public function rules(): array
    {
        $fiscalYear = $this->route('fiscal_year');
        $fiscalYearId = $fiscalYear instanceof FiscalYear ? $fiscalYear->id : $fiscalYear;

        return [
            'name'       => [
                'required',
                'string',
                'max:100',
                Rule::unique('fiscal_years', 'name')->ignore($fiscalYearId)->whereNull('deleted_at'),
            ],
            'start_date' => ['required', 'date'],
            'end_date'   => ['required', 'date', 'after_or_equal:start_date'],
            'status'     => ['nullable', 'string', Rule::in([FiscalYear::STATUS_OPEN, FiscalYear::STATUS_CLOSED])],
            'notes'      => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name'       => 'اسم السنة المالية',
            'start_date' => 'تاريخ بداية السنة المالية',
            'end_date'   => 'تاريخ نهاية السنة المالية',
            'status'     => 'حالة السنة المالية',
            'notes'      => 'الملاحظات',
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique'             => 'اسم السنة المالية مستخدم مسبقاً، يرجى اختيار اسم آخر.',
            'end_date.after_or_equal' => 'تاريخ نهاية السنة المالية يجب أن يكون مساوياً أو لاحقاً لتاريخ البداية.',
            'status.in'               => 'حالة السنة المالية يجب أن تكون مفتوحة (open) أو مغلقة (closed).',
        ];
    }
}
