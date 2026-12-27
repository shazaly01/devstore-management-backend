<?php

namespace App\Http\Requests\Store;

use App\Models\CostCenter;
use App\Services\StoreUnitPolicyService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class UpdateWarehouseRequest extends FormRequest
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
            'name'           => ['required', 'string', 'max:255'],
            'location'       => ['nullable', 'string', 'max:255'],
            'cost_center_id' => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'wholesale_only' => ['nullable', 'boolean'],
            'default_to_largest_unit' => ['sometimes', 'boolean'],
            'thermal_header_enabled' => ['sometimes', 'boolean'],
            'barcode_invoice_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * التحقق من أن مركز التكلفة الجديد (إن تم تغييره) نشط وطرفي بدون فروع
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $store = $this->route('store');

                if (
                    $store
                    && $this->has('wholesale_only')
                    && !$store->wholesale_only
                    && filter_var($this->input('wholesale_only'), FILTER_VALIDATE_BOOLEAN)
                ) {
                    try {
                        app(StoreUnitPolicyService::class)->assertStoreHasNoFractionalStock($store);
                    } catch (ValidationException $e) {
                        foreach ($e->errors() as $key => $messages) {
                            foreach ($messages as $message) {
                                $validator->errors()->add($key, $message);
                            }
                        }
                    }
                }

                if (!$this->has('cost_center_id')) {
                    return;
                }

                $costCenterId = $this->input('cost_center_id');
                if (empty($costCenterId)) {
                    return;
                }

                if ($store && (int) $store->cost_center_id === (int) $costCenterId) {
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
            'name.required'     => 'اسم المخزن مطلوب لتعديل البيانات.',
            'name.string'       => 'يجب أن يكون اسم المخزن نصاً صحيحاً.',
            'name.max'          => 'اسم المخزن طويل جداً، الحد الأقصى 255 حرفاً.',
            'location.string'   => 'يجب أن يكون الموقع نصاً صحيحاً.',
            'location.max'      => 'الموقع طويل جداً، الحد الأقصى 255 حرفاً.',
            'is_active.required'=> 'حالة نشاط المخزن مطلوبة لتحديد إمكانية التوريد والصرف.',
            'is_active.boolean' => 'يجب أن تكون حالة النشاط (مفعل أو معطل) فقط.',
            'cost_center_id.integer' => 'معرف مركز التكلفة غير صالح.',
            'cost_center_id.exists'  => 'مركز التكلفة المحدد غير موجود في النظام.',
        ];
    }
}
