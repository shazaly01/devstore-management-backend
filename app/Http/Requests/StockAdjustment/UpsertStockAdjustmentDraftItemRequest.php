<?php

namespace App\Http\Requests\StockAdjustment;

use Illuminate\Foundation\Http\FormRequest;

class UpsertStockAdjustmentDraftItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        $adjustment = $this->route('stock_adjustment');

        return $adjustment
            ? $this->user()->can('update', $adjustment)
            : $this->user()->can('createDraft', \App\Models\StockAdjustment::class);
    }

    public function rules(): array
    {
        return [
            'item_id'                   => ['required', 'integer', 'exists:items,id'],
            'mode'                      => ['nullable', 'string', 'in:replace,add'],
            'lines'                     => ['required', 'array', 'min:1'],
            'lines.*.item_unit_id'      => ['required', 'integer', 'exists:item_units,id'],
            'lines.*.physical_quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.unit_cost'         => ['nullable', 'numeric', 'min:0'],
            'lines.*.item_batch_id'     => ['nullable', 'integer', 'exists:item_batches,id'],
            'lines.*.batch_number'      => ['nullable', 'string', 'max:100'],
            'lines.*.expiry_date'       => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'item_id.required'                  => 'معرف الصنف مطلوب.',
            'item_id.exists'                    => 'الصنف المحدد غير موجود.',
            'mode.in'                           => 'وضع الإدخال يجب أن يكون replace أو add.',
            'lines.required'                    => 'يجب إرسال سطر واحد على الأقل للكمية الفعلية.',
            'lines.*.item_unit_id.required'     => 'وحدة القياس مطلوبة.',
            'lines.*.physical_quantity.min'     => 'الكمية الفعلية لا يمكن أن تكون سالبة.',
            'lines.*.unit_cost.min'             => 'تكلفة الوحدة لا يمكن أن تكون سالبة.',
            'lines.*.expiry_date.date'          => 'صيغة تاريخ الصلاحية غير صحيحة.',
        ];
    }
}
