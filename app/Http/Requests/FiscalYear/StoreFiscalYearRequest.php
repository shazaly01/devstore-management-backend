<?php

namespace App\Http\Requests\FiscalYear;

use App\Models\FiscalYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFiscalYearRequest extends FormRequest
{
    /**
     * تحديد صلاحية تنفيذ الطلب (تُفحص عبر الـ Policy في المتحكم)
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق لإنشاء سنة مالية جديدة
     */
    public function rules(): array
    {
        return [
            'name'       => [
                'required',
                'string',
                'max:100',
                Rule::unique('fiscal_years', 'name')->whereNull('deleted_at'),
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
