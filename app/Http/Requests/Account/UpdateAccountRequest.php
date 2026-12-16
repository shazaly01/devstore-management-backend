<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // جلب معرف الحساب الحالي من المسار (Route Parameter) لتخطي شرط الـ Unique أثناء التحديث
        $accountId = $this->route('account');

        return [
            'name'                 => ['required', 'string', 'max:255'],
            'type'                 => ['sometimes', 'string', Rule::in(['cash', 'bank', 'customer', 'supplier', 'expense', 'income', 'normal'])],
            'nature'               => ['sometimes', 'string', Rule::in(['debit', 'credit'])],
            'requires_cost_center' => ['sometimes', 'boolean'],
            'opening_balance'      => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'            => 'اسم الحساب المالي مطلوب عند التعديل.',
            'name.string'              => 'يجب أن يكون اسم الحساب نصاً صحيحاً.',
            'name.max'                 => 'اسم الحساب طويل جداً، الحد الأقصى 255 حرفاً.',
            'type.in'                  => 'نوع الحساب المختار غير صالح.',
            'nature.in'                => 'طبيعة الحساب يجب أن تكون مدين (debit) أو دائن (credit).',
            'opening_balance.numeric'  => 'يجب أن يكون الرصيد الافتتاحي قيمة رقمية صحيحة.',
            'opening_balance.min'      => 'لا يمكن أن يكون الرصيد الافتتاحي أقل من صفر.',
        ];
    }
}
