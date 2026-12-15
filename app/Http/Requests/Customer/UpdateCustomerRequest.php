<?php

namespace App\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name'            => ['required', 'string', 'max:255'],
            'phone'           => ['nullable', 'string', 'max:50'],
            'email'           => ['nullable', 'email', 'max:255'],
            'credit_limit'    => ['nullable', 'numeric', 'min:0'],
            'opening_balance'         => ['nullable', 'numeric'], // استقبال وتأمين الرصيد الافتتاحي المعدل للعميل (يسمح بالسالب للدفعات المقدمة)
            'price_list_id'           => ['nullable', 'exists:price_lists,id'], // السماح بتعديل فئة سعر العميل بشكل آمن
            'sales_representative_id' => ['nullable', 'integer', Rule::exists('sales_representatives', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * Get the custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'name.required'            => 'اسم العميل مطلوب لتعديل البيانات.',
            'name.string'              => 'يجب أن يكون اسم العميل نصاً صحيحاً.',
            'name.max'                 => 'اسم العميل طويل جداً، الحد الأقصى 255 حرفاً.',
            'phone.max'                => 'رقم الهاتف طويل جداً، الحد الأقصى 50 حرفاً.',
            'email.email'              => 'صيغة البريد الإلكتروني المدخل غير صالحة.',
            'email.max'                => 'البريد الإلكتروني طويل جداً، الحد الأقصى 255 حرفاً.',
            'credit_limit.numeric'     => 'يجب أن يكون الحد الائتماني قيمة رقمية صحيحة.',
            'credit_limit.min'         => 'لا يمكن أن يكون الحد الائتماني أقل من صفر.',
            'opening_balance.numeric'  => 'يجب أن يكون الرصيد الافتتاحي المعدل قيمة رقمية.',
            'price_list_id.exists'           => 'فئة قائمة الأسعار المعدلة غير موجودة بالنظام.',
            'sales_representative_id.exists' => 'مندوب المبيعات المحدد غير موجود بالنظام.',
        ];
    }
}
