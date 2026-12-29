<?php

namespace App\Http\Requests\User;

use App\Models\CostCenter;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $normalized = User::normalizePhoneNumber($this->input('phone'));
            $this->merge(['phone' => $normalized !== '' ? $normalized : null]);
        }
    }

    public function rules(): array
    {
        $user = $this->route('user');
        $userId = $user instanceof User ? $user->id : $user;

        return [
            'full_name'     => 'required|string|max:255',
            'username'      => [
                'required',
                'string',
                'max:255',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'email'         => [
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId),
            ],
            'phone'         => [
                'nullable',
                'string',
                'max:30',
                Rule::unique('users', 'phone')->whereNull('deleted_at')->ignore($userId),
            ],
            'password'      => ['nullable', 'confirmed', Password::defaults()],
            'roles'         => 'required|array',
            'roles.*'       => 'string|exists:roles,name,guard_name,api',
            'type'          => 'required|string|in:regular,designer,technician',

            // التحقق من صحة وجود المعرفات عند التحديث
            'store_id'                => 'nullable|exists:stores,id',
            'treasury_id'             => 'nullable|exists:treasuries,id',
            'bank_id'                 => 'nullable|exists:banks,id',
            'cost_center_id'          => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'sales_representative_id' => [
                'nullable',
                'integer',
                Rule::exists('sales_representatives', 'id')->whereNull('deleted_at'),
                // مستخدم واحد فقط لكل مندوب لضمان وضوح المسؤولية عن المسودات والنقد المحصّل
                Rule::unique('users', 'sales_representative_id')->whereNull('deleted_at')->ignore($userId),
            ],
            'employee_id'             => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->whereNull('deleted_at'),
                Rule::unique('users', 'employee_id')->whereNull('deleted_at')->ignore($userId),
            ],

            // ضبط التحكم بالمخزون
            'stock_control'  => 'nullable|boolean',

            // فئة سعر البيع الافتراضية (اختيارية)
            'price_list_id'  => ['nullable', 'integer', Rule::exists('price_lists', 'id')->whereNull('deleted_at')],
        ];
    }

    public function messages(): array
    {
        return [
            'sales_representative_id.unique' => 'هذا المندوب مرتبط بمستخدم آخر بالفعل. لكل مندوب حساب مستخدم واحد فقط.',
            'employee_id.unique'             => 'هذا الموظف مرتبط بمستخدم آخر بالفعل. لكل موظف حساب مستخدم واحد فقط.',
            'employee_id.exists'             => 'الموظف المختار غير موجود.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (!$this->filled('cost_center_id')) {
                    return;
                }

                $costCenter = CostCenter::find($this->input('cost_center_id'));
                if ($costCenter && !$costCenter->is_active) {
                    $validator->errors()->add('cost_center_id', 'مركز التكلفة المحدد غير مفعل حالياً.');
                } elseif ($costCenter && $costCenter->hasChildren()) {
                    $validator->errors()->add('cost_center_id', 'لا يمكن ربط المستخدم بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.');
                }
            },
        ];
    }
}