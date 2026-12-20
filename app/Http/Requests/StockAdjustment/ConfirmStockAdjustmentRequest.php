<?php

namespace App\Http\Requests\StockAdjustment;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmStockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $adjustment = $this->route('stock_adjustment');

        return $adjustment && $this->user()->can('confirm', $adjustment);
    }

    public function rules(): array
    {
        return [
            'zero_uncounted'      => ['nullable', 'boolean'],
            'movement_resolution' => ['nullable', 'string', 'in:keep_physical,adjust_by_delta'],
            'adjustment_date'     => ['nullable', 'date'],
            'notes'               => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'movement_resolution.in' => 'خيار معالجة الأصناف المتحركة غير صالح.',
            'adjustment_date.date'   => 'صيغة تاريخ التسوية غير صحيحة.',
        ];
    }
}
