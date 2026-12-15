<?php

namespace App\Http\Requests\CostCenter;

use App\Models\CostCenter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCostCenterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $costCenter = $this->route('cost_center');
        $costCenterId = $costCenter instanceof CostCenter ? $costCenter->id : $costCenter;

        return [
            'parent_id'   => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'code'        => ['required', 'string', 'max:50', Rule::unique('cost_centers', 'code')->ignore($costCenterId)],
            'name'        => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active'   => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $parentId = $this->input('parent_id');
                if (empty($parentId)) {
                    return;
                }

                $costCenter = $this->route('cost_center');
                if (!$costCenter instanceof CostCenter) {
                    $costCenter = CostCenter::find($costCenter);
                }

                if ($costCenter && in_array((int) $parentId, $costCenter->getSelfAndDescendantIds(), true)) {
                    $validator->errors()->add(
                        'parent_id',
                        'لا يمكن جعل مركز التكلفة تابعاً لنفسه أو لأحد فروعه.'
                    );
                    return;
                }

                $parent = CostCenter::find($parentId);
                if ($parent && $parent->hasLinkedTransactions()) {
                    $validator->errors()->add(
                        'parent_id',
                        'لا يمكن التفريع من مركز تكلفة مرتبط بحركات مالية أو مستندات سابقة.'
                    );
                }
            },
        ];
    }

    public function attributes(): array
    {
        return [
            'parent_id'   => 'مركز التكلفة الأب',
            'code'        => 'كود مركز التكلفة',
            'name'        => 'اسم مركز التكلفة',
            'description' => 'الوصف',
            'is_active'   => 'حالة التفعيل',
        ];
    }
}
