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
     * old_price الفارغ يعني فئة لم يُسجل لها سعر بعد في هذه الوحدة.
     * units اختيارية لتعديل تكلفة الوحدة أو معامل تحويلها
     */
    public function rules(): array
    {
        return [
            'prices'                 => ['required_without_all:units,profit_margin', 'array'],
            'prices.*.item_unit_id'  => ['required', 'integer'],
            'prices.*.price_list_id' => ['nullable', 'integer', Rule::exists('price_lists', 'id')->whereNull('deleted_at')],
            'prices.*.old_price'     => ['nullable', 'numeric', 'min:0'],
            'prices.*.price'         => ['required', 'numeric', 'gt:0', 'max:99999999999'],

            'units'                         => ['sometimes', 'array'],
            'units.*.item_unit_id'          => ['required', 'integer', 'distinct'],
            'units.*.old_cost'              => ['required_with:units.*.cost', 'numeric', 'min:0'],
            'units.*.cost'                  => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999999'],
            'units.*.old_conversion_factor' => ['required_with:units.*.conversion_factor', 'numeric'],
            'units.*.conversion_factor'     => ['sometimes', 'required', 'numeric', 'min:0.0001', 'max:99999999'],

            'profit_margin'                 => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999.99'],
        ];
    }

    public function messages(): array
    {
        return [
            'prices.required_without_all'    => 'لا توجد أسعار متغيرة للحفظ.',
            'prices.*.price_list_id.exists'  => 'فئة السعر المحددة غير موجودة.',
            'prices.*.price.required'        => 'يرجى كتابة السعر.',
            'prices.*.price.numeric'         => 'السعر يجب أن يكون رقماً.',
            'prices.*.price.gt'              => 'السعر يجب أن يكون أكبر من صفر.',
            'units.*.cost.required'          => 'يرجى كتابة التكلفة.',
            'units.*.cost.numeric'           => 'التكلفة يجب أن تكون رقماً.',
            'units.*.cost.min'               => 'التكلفة لا يمكن أن تكون سالبة.',
            'units.*.conversion_factor.required' => 'يرجى كتابة معامل التحويل.',
            'units.*.conversion_factor.numeric'  => 'معامل التحويل يجب أن يكون رقماً.',
            'units.*.conversion_factor.min'      => 'معامل التحويل يجب أن يكون أكبر من صفر.',
            'profit_margin.numeric'          => 'نسبة الربح يجب أن تكون رقماً.',
            'profit_margin.min'              => 'نسبة الربح لا يمكن أن تكون سالبة.',
            'profit_margin.max'              => 'نسبة الربح أكبر من الحد المسموح.',
        ];
    }
}
