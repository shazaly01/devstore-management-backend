<?php

namespace App\Http\Requests\SalesRepresentative;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSalesRepresentativeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $salesRepresentative = $this->route('sales_representative');

        return $salesRepresentative && $this->user()->can('update', $salesRepresentative);
    }

    public function rules(): array
    {
        return [
            'name'            => ['sometimes', 'required', 'string', 'max:255'],
            'phone'           => ['nullable', 'string', 'max:50'],
            'email'           => ['nullable', 'email', 'max:255'],
            'territory'             => ['nullable', 'string', 'max:255'],
            'commission_rate'       => ['nullable', 'numeric', 'min:0', 'max:100'],
            'sales_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'opening_balance'       => ['nullable', 'numeric'],
            'is_active'       => ['sometimes', 'boolean'],
            'notes'           => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'           => 'اسم المندوب مطلوب.',
            'name.max'                => 'اسم المندوب يجب ألا يتجاوز 255 حرفاً.',
            'phone.max'               => 'رقم الهاتف يجب ألا يتجاوز 50 حرفاً.',
            'email.email'             => 'صيغة البريد الإلكتروني غير صالحة.',
            'territory.max'           => 'اسم المنطقة/الخط يجب ألا يتجاوز 255 حرفاً.',
            'commission_rate.numeric'       => 'نسبة عمولة التحصيل يجب أن تكون قيمة رقمية.',
            'commission_rate.min'           => 'لا يمكن أن تكون نسبة عمولة التحصيل أقل من 0%.',
            'commission_rate.max'           => 'لا يمكن أن تتجاوز نسبة عمولة التحصيل 100%.',
            'sales_commission_rate.numeric' => 'نسبة عمولة عمل الفاتورة يجب أن تكون قيمة رقمية.',
            'sales_commission_rate.min'     => 'لا يمكن أن تكون نسبة عمولة عمل الفاتورة أقل من 0%.',
            'sales_commission_rate.max'     => 'لا يمكن أن تتجاوز نسبة عمولة عمل الفاتورة 100%.',
            'opening_balance.numeric' => 'الرصيد الافتتاحي يجب أن يكون قيمة رقمية.',
        ];
    }
}
