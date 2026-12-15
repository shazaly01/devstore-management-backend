<?php

namespace App\Http\Requests\SalesRepresentative;

use App\Models\SalesRepresentative;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalesRepresentativeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', SalesRepresentative::class);
    }

    public function rules(): array
    {
        return [
            'code'            => ['required', 'string', 'max:50', Rule::unique('sales_representatives', 'code')],
            'name'            => ['required', 'string', 'max:255'],
            'phone'           => ['nullable', 'string', 'max:50'],
            'email'           => ['nullable', 'email', 'max:255'],
            'territory'       => ['nullable', 'string', 'max:255'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'opening_balance' => ['nullable', 'numeric'],
            'is_active'       => ['sometimes', 'boolean'],
            'notes'           => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required'           => 'كود المندوب مطلوب وإلزامي.',
            'code.unique'             => 'كود المندوب مسجل مسبقاً في النظام.',
            'code.max'                => 'كود المندوب يجب ألا يتجاوز 50 حرفاً.',
            'name.required'           => 'اسم المندوب مطلوب وإلزامي.',
            'name.max'                => 'اسم المندوب يجب ألا يتجاوز 255 حرفاً.',
            'phone.max'               => 'رقم الهاتف يجب ألا يتجاوز 50 حرفاً.',
            'email.email'             => 'صيغة البريد الإلكتروني غير صالحة.',
            'territory.max'           => 'اسم المنطقة/الخط يجب ألا يتجاوز 255 حرفاً.',
            'commission_rate.numeric' => 'نسبة العمولة يجب أن تكون قيمة رقمية.',
            'commission_rate.min'     => 'لا يمكن أن تكون نسبة العمولة أقل من 0%.',
            'commission_rate.max'     => 'لا يمكن أن تتجاوز نسبة العمولة 100%.',
            'opening_balance.numeric' => 'الرصيد الافتتاحي يجب أن يكون قيمة رقمية.',
        ];
    }
}
