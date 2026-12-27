<?php

namespace App\Http\Requests\Item;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateItemPricesRequest extends FormRequest
{
    /**
     * الصلاحية تُفحص في الـ Controller عبر ItemPolicy::update
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * الأسعار المتغيرة فقط، ومع كل سعر قيمته القديمة لكشف تعديل مستخدم آخر.
     * old_price الفارغ يعني فئة لم يُسجل لها سعر بعد في هذه الوحدة
     */
    public function rules(): array
    {
        return [
            'prices'                 => ['required', 'array', 'min:1'],
            'prices.*.item_unit_id'  => ['required', 'integer'],
            'prices.*.price_list_id' => ['nullable', 'integer', Rule::exists('price_lists', 'id')->whereNull('deleted_at')],
            'prices.*.old_price'     => ['nullable', 'numeric', 'min:0'],
            'prices.*.price'         => ['required', 'numeric', 'gt:0', 'max:99999999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'prices.required'                => 'لا توجد أسعار متغيرة للحفظ.',
            'prices.*.price_list_id.exists'  => 'فئة السعر المحددة غير موجودة.',
            'prices.*.price.required'        => 'يرجى كتابة السعر.',
            'prices.*.price.numeric'         => 'السعر يجب أن يكون رقماً.',
            'prices.*.price.gt'              => 'السعر يجب أن يكون أكبر من صفر.',
        ];
    }
}
