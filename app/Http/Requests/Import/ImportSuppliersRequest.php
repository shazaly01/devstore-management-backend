<?php

namespace App\Http\Requests\Import;

use Illuminate\Foundation\Http\FormRequest;

class ImportSuppliersRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتنفيذ الاستيراد
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * تطبيع الحقول النصية القادمة كأرقام من ملفات الإكسيل قبل التحقق
     */
    protected function prepareForValidation(): void
    {
        $suppliers = $this->input('suppliers');

        if (!is_array($suppliers)) {
            return;
        }

        $stringFields = ['name', 'phone', 'tax_number'];

        $normalizedSuppliers = array_map(function ($row) use ($stringFields) {
            if (!is_array($row)) {
                return $row;
            }

            foreach ($stringFields as $field) {
                if (!array_key_exists($field, $row)) {
                    continue;
                }

                $value = $row[$field];
                if (is_int($value) || is_float($value) || is_string($value)) {
                    $trimmed = trim((string) $value);
                    $row[$field] = $trimmed === '' ? null : $trimmed;
                }
            }

            return $row;
        }, $suppliers);

        $this->merge(['suppliers' => $normalizedSuppliers]);
    }

    /**
     * القواعد الصارمة للتحقق من مصفوفة الموردين الممررة من الواجهة
     */
    public function rules(): array
    {
        return [
            'suppliers'                   => ['required', 'array', 'min:1'],
            'suppliers.*.name'            => ['required', 'string', 'max:255'],
            'suppliers.*.phone'           => ['nullable', 'string', 'max:50'],
            'suppliers.*.tax_number'      => ['nullable', 'string', 'max:50'],
            'suppliers.*.opening_balance' => ['nullable', 'numeric'],
        ];
    }

    /**
     * رسائل الخطأ التفصيلية المعربة لكل عنصر داخل المصفوفة
     */
    public function messages(): array
    {
        return [
            'suppliers.required'                   => 'يجب إرسال مصفوفة بيانات الموردين المراد استيرادها.',
            'suppliers.array'                      => 'هيكل البيانات المرسل يجب أن يكون مصفوفة صالحة.',
            'suppliers.min'                        => 'يجب أن يحتوي الملف على مورد واحد على الأقل للاستيراد.',
            'suppliers.*.name.required'            => 'اسم المورد مطلوب في كل صف مستورد.',
            'suppliers.*.name.string'              => 'اسم المورد يجب أن يكون نصاً صحيحاً.',
            'suppliers.*.name.max'                 => 'اسم المورد لا يمكن أن يتجاوز 255 حرفاً.',
            'suppliers.*.phone.max'                => 'رقم الهاتف لا يمكن أن يتجاوز 50 حرفاً.',
            'suppliers.*.tax_number.max'           => 'الرقم الضريبي لا يمكن أن يتجاوز 50 حرفاً.',
            'suppliers.*.opening_balance.numeric'  => 'الرصيد الافتتاحي يجب أن يكون قيمة رقمية.',
        ];
    }

    /**
     * أسماء الحقول المعربة لظهور تنبيهات واضحة
     */
    public function attributes(): array
    {
        return [
            'suppliers'                   => 'قائمة الموردين',
            'suppliers.*.name'            => 'اسم المورد',
            'suppliers.*.phone'           => 'رقم الهاتف',
            'suppliers.*.tax_number'      => 'الرقم الضريبي',
            'suppliers.*.opening_balance' => 'الرصيد الافتتاحي',
        ];
    }
}