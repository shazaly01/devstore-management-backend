<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DashboardFilterRequest extends FormRequest
{
    /**
     * تحديد صلاحية تمرير الطلب (تتم إدارتها مركزيّاً عبر الـ Policies والـ Middleware)
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق من معاملات فلترة لوحة التحكم
     */
    public function rules(): array
    {
        $rules = [
            'from_date'   => ['nullable', 'date', 'date_format:Y-m-d'],
            'to_date'     => ['nullable', 'date', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'expiry_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ];

        // التحقق من مركز التكلفة لغير المقيّدين فقط؛ المقيّد يُفرض مركزه في المتحكم لمنع كشف وجود معرفات أخرى
        if ($this->user()?->scopedCostCenterId() === null) {
            $rules['cost_center_id'] = [
                'nullable',
                'integer',
                Rule::exists('cost_centers', 'id')->whereNull('deleted_at'),
            ];
        }

        return $rules;
    }
}
