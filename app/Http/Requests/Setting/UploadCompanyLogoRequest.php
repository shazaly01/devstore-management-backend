<?php

namespace App\Http\Requests\Setting;

use Illuminate\Foundation\Http\FormRequest;

class UploadCompanyLogoRequest extends FormRequest
{
    /**
     * تحديد ما إذا كان المستخدم مخولاً لتنفيذ هذا الطلب (يتم التحقق عبر Policy في المتحكم).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق الصارمة لملف شعار الشركة لمنع الملفات الضارة وقنابل الأبعاد.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'logo' => [
                'required',
                'file',
                'image',
                'mimes:png,jpg,jpeg,webp',
                'mimetypes:image/png,image/jpeg,image/webp',
                'max:4096',
                'dimensions:min_width=32,min_height=32,max_width=4000,max_height=4000',
            ],
        ];
    }

    /**
     * تخصيص رسائل الخطأ باللغة العربية.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'logo.required' => 'يرجى اختيار صورة الشعار قبل الرفع.',
            'logo.file' => 'الملف المرفوع غير صالح.',
            'logo.image' => 'يجب أن يكون الملف المرفوع صورة حقيقية.',
            'logo.mimes' => 'صيغة الشعار غير مدعومة؛ الصيغ المسموحة فقط هي: PNG, JPG, JPEG, WEBP.',
            'logo.mimetypes' => 'نوع محتوى الملف غير مسموح به أمنياً.',
            'logo.max' => 'حجم صورة الشعار يجب ألا يتجاوز 2 ميجابايت.',
            'logo.dimensions' => 'أبعاد الشعار يجب أن تكون بين 32×32 بكسل و 2500×2500 بكسل.',
        ];
    }
}