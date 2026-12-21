<?php

namespace App\Http\Requests\Employee;

use App\Models\CostCenter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * تحقق مشترك لطلبات إنشاء وتعديل الموظف بخصوص الفرع (مركز التكلفة):
 * - موظف الفرع المقيّد يُثبَّت موظفوه على فرعه تلقائياً.
 * - الفرع إلزامي فقط عند وجود مراكز تكلفة نشطة (نفس سياسة السندات)، لأن مصروف الراتب وسندات الصرف
 *   الجماعية تُحمَّل على فرع الموظف.
 * - يجب أن يكون الفرع مفعلاً وطرفياً (بلا فروع أبناء).
 */
class EmployeeCostCenterRule
{
    public static function prepare(FormRequest $request): void
    {
        $user = $request->user();

        if ($user && $user->scopedCostCenterId()) {
            $request->merge(['cost_center_id' => $user->resolveDefaultCostCenterId()]);
        }
    }

    public static function validate(Validator $validator, mixed $costCenterId): void
    {
        if (empty($costCenterId)) {
            if (CostCenter::hasActiveLeafCenters()) {
                $validator->errors()->add('cost_center_id', 'يجب تحديد فرع الموظف (مركز التكلفة) لتحميل مصروف راتبه عليه.');
            }

            return;
        }

        $costCenter = CostCenter::find($costCenterId);

        if (!$costCenter) {
            return;
        }

        if (!$costCenter->is_active) {
            $validator->errors()->add('cost_center_id', 'مركز التكلفة المحدد غير مفعل حالياً.');
        } elseif ($costCenter->hasChildren()) {
            $validator->errors()->add('cost_center_id', 'لا يمكن الربط بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.');
        }
    }

    public static function attributes(): array
    {
        return [
            'name'                 => 'اسم الموظف',
            'phone'                => 'رقم الهاتف',
            'email'                => 'البريد الإلكتروني',
            'national_id'          => 'الرقم الوطني',
            'job_title'            => 'المسمى الوظيفي',
            'basic_salary'         => 'الراتب الشهري',
            'hire_date'            => 'تاريخ التعيين',
            'cost_center_id'       => 'الفرع / مركز التكلفة',
            'opening_balance'      => 'الرصيد الافتتاحي',
            'opening_balance_side' => 'نوع الرصيد الافتتاحي',
            'notes'                => 'الملاحظات',
        ];
    }
}
