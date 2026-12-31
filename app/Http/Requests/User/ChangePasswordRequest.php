<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/**
 * تغيير المستخدم لكلمة مروره بنفسه.
 * صاحب الكلمة المؤقتة لا يُطلب منه إدخالها مرة ثانية لأنه دخل بها للتو.
 */
class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => [
                Rule::requiredIf(!$this->user()->must_change_password),
                'nullable',
                'string',
            ],
            'password'         => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'أدخل كلمة المرور الحالية.',
            'current_password.string'   => 'كلمة المرور الحالية غير صالحة.',
            'password.required'         => 'أدخل كلمة المرور الجديدة.',
            'password.string'           => 'كلمة المرور الجديدة غير صالحة.',
            'password.confirmed'        => 'كلمتا المرور غير متطابقتين.',
            'password.min'              => 'كلمة المرور الجديدة يجب ألا تقل عن :min أحرف أو أرقام.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $user = $this->user();

                if (!$user->must_change_password
                    && !Hash::check((string) $this->input('current_password'), $user->password)) {
                    $validator->errors()->add('current_password', 'كلمة المرور الحالية غير صحيحة.');

                    return;
                }

                if (Hash::check((string) $this->input('password'), $user->password)) {
                    $validator->errors()->add('password', 'اختر كلمة مرور مختلفة عن الحالية.');
                }
            },
        ];
    }
}
