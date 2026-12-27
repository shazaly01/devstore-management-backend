<?php

namespace App\Http\Requests\PriceList;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePriceListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('price_lists', 'name')
                    ->whereNull('deleted_at')
                    ->ignore($this->route('price_list')),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم فئة السعر مطلوب (مثال: جملة، قطاعي).',
            'name.max'      => 'اسم فئة السعر طويل جداً، الحد الأقصى 100 حرف.',
            'name.unique'   => 'توجد فئة سعر أخرى بنفس الاسم.',
        ];
    }
}
