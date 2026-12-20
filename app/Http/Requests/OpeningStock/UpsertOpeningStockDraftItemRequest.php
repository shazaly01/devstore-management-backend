<?php

namespace App\Http\Requests\OpeningStock;

use Illuminate\Foundation\Http\FormRequest;

class UpsertOpeningStockDraftItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        $openingStock = $this->route('opening_stock');

        return $openingStock
            ? $this->user()->can('update', $openingStock)
            : $this->user()->can('createDraft', \App\Models\OpeningStock::class);
    }

    public function rules(): array
    {
        return [
            'item_id'               => ['required', 'integer', 'exists:items,id'],
            'mode'                  => ['nullable', 'string', 'in:replace,add'],
            'lines'                 => ['required', 'array', 'min:1'],
            'lines.*.item_unit_id'  => ['required', 'integer', 'exists:item_units,id'],
            'lines.*.quantity'      => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_cost'     => ['required', 'numeric', 'gte:0'],
            'lines.*.item_batch_id' => ['nullable', 'integer', 'exists:item_batches,id'],
            'lines.*.batch_number'  => ['nullable', 'string', 'max:100'],
            'lines.*.expiry_date'   => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'item_id.required'              => 'معرف الصنف مطلوب.',
            'item_id.exists'                => 'الصنف المحدد غير موجود.',
            'mode.in'                       => 'وضع الإدخال يجب أن يكون replace أو add.',
            'lines.required'                => 'يجب إرسال سطر واحد على الأقل للكمية.',
            'lines.*.item_unit_id.required' => 'وحدة القياس مطلوبة.',
            'lines.*.quantity.gt'           => 'يجب أن تكون الكمية أكبر من الصفر.',
            'lines.*.unit_cost.gte'         => 'تكلفة الوحدة لا يمكن أن تكون سالبة.',
            'lines.*.expiry_date.date'      => 'صيغة تاريخ الصلاحية غير صحيحة.',
        ];
    }
}
