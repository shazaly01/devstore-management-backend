<?php

namespace App\Http\Requests\Account;

use App\Models\Account;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                 => ['required', 'string', 'max:255'],
            'parent_id'            => [
                'required',
                'integer',
                Rule::exists('accounts', 'id')->whereNull('deleted_at'),
            ],
            'type'                 => ['nullable', 'string', Rule::in(['cash', 'bank', 'customer', 'supplier', 'expense', 'income', 'normal'])],
            'nature'               => ['nullable', 'string', Rule::in(['debit', 'credit'])],
            'requires_cost_center' => ['sometimes', 'boolean'],
            'opening_balance'      => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->has('parent_id')) {
                return;
            }

            $parent = Account::withCount('journalLines')->find($this->input('parent_id'));
            if (!$parent) {
                return;
            }

            if ($parent->isControlAccount()) {
                $validator->errors()->add(
                    'parent_id',
                    'لا يمكن تفريع حسابات يدوياً تحت هذا الحساب الحاكم؛ تُدار حساباته التفصيلية من شاشته المخصصة.'
                );
                return;
            }

            if ((int) $parent->journal_lines_count > 0) {
                $validator->errors()->add(
                    'parent_id',
                    'لا يمكن تفريع حسابات تحت حساب طرفي مسجلة عليه قيود مالية سابقة حفاظاً على توازن التقارير المالية.'
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.required'            => 'اسم الحساب المالي مطلوب ولا يمكن تركه فارغاً.',
            'name.string'              => 'يجب أن يكون اسم الحساب نصاً صحيحاً.',
            'name.max'                 => 'اسم الحساب طويل جداً، الحد الأقصى 255 حرفاً.',
            'parent_id.required'       => 'يجب اختيار الحساب الرئيسي (الأب) للتفريع منه داخل الشجرة القياسية.',
            'parent_id.exists'         => 'الحساب الأب المختار غير موجود في شجرة الحسابات.',
            'type.in'                  => 'نوع الحساب المختار غير صالح.',
            'nature.in'                => 'طبيعة الحساب يجب أن تكون مدين (debit) أو دائن (credit).',
            'opening_balance.numeric'  => 'يجب أن يكون الرصيد الافتتاحي قيمة رقمية صحيحة.',
            'opening_balance.min'      => 'لا يمكن أن يكون الرصيد الافتتاحي أقل من صفر.',
        ];
    }
}
