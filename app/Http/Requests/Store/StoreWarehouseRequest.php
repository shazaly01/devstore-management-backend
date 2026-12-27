<?php

namespace App\Http\Requests\Store;

use App\Models\CostCenter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWarehouseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name'            => ['required', 'string', 'max:255'],
            'location'        => ['nullable', 'string', 'max:255'],
            'cost_center_id'  => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'wholesale_only'  => ['nullable', 'boolean'],
            'default_to_largest_unit' => ['sometimes', 'boolean'],
            'thermal_header_enabled' => ['sometimes', 'boolean'],
            'barcode_invoice_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * التحقق من أن مركز التكلفة المختار (إن وُجد) نشط وطرفي بدون فروع
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $costCenterId = $this->input('cost_center_id');
                if (empty($costCenterId)) {
                    return;
                }

                $costCenter = CostCenter::find((int) $costCenterId);
                if (!$costCenter) {
                    return;
                }

                if (!$costCenter->is_active) {
                    $validator->errors()->add('cost_center_id', 'مركز التكلفة المحدد غير مفعل حالياً.');
                } elseif ($costCenter->hasChildren()) {
                    $validator->errors()->add('cost_center_id', 'لا يمكن ربط المخزن بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.');
                }
            },
        ];
    }

    /**
     * الحصول على رسائل الخطأ المخصصة بالعربية
     */
    public function messages(): array
    {
        return [
            'name.required'            => 'اسم المخزن أو المستودع مطلوب ولا يمكن تركه فارغاً.',
            'name.string'              => 'يجب أن يكون اسم المخزن نصاً صحيحاً.',
            'name.max'                 => 'اسم المخزن طويل جداً، الحد الأقصى 255 حرفاً.',
            'location.string'          => 'يجب أن يكون عنوان الموقع نصاً صحيحاً.',
            'location.max'             => 'الموقع طويل جداً، الحد الأقصى 255 حرفاً.',
            'cost_center_id.integer'   => 'معرف مركز التكلفة غير صالح.',
            'cost_center_id.exists'    => 'مركز التكلفة المحدد غير موجود في النظام.',
        ];
    }
}
