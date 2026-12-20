<?php

declare(strict_types=1);

namespace App\Http\Requests\Setting;

use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SystemResetRequest extends FormRequest
{
    /**
     * التحقق المسبق من صلاحية التصفير لإرجاع 403 فوراً قبل التحقق من المدخلات.
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('reset', Setting::class);
    }

    /**
     * قواعد التحقق من طلب تصفير النظام.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'mode'                => ['required', 'string', Rule::in(['transactions_only', 'full'])],
            'password'            => ['required', 'string'],
            'confirmation_phrase' => ['required', 'string'],
        ];
    }

    /**
     * التحقق الصارم من كلمة مرور المستخدم الحالي ومطابقة عبارة التأكيد الحرفية لوضع التصفير.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = $this->user();
            $password = (string) $this->input('password');

            if (! $user || ! Hash::check($password, (string) $user->password)) {
                $validator->errors()->add('password', 'كلمة المرور غير صحيحة.');
            }

            $mode = (string) $this->input('mode');
            $expectedPhrase = match ($mode) {
                'transactions_only' => 'RESET-TRANSACTIONS',
                'full'              => 'RESET-ALL-SYSTEM',
                default             => null,
            };

            $providedPhrase = (string) $this->input('confirmation_phrase');

            if ($expectedPhrase !== null && ! hash_equals($expectedPhrase, $providedPhrase)) {
                $validator->errors()->add(
                    'confirmation_phrase',
                    "عبارة التأكيد غير مطابقة. يرجى كتابة ({$expectedPhrase}) حرفياً."
                );
            }
        });
    }

    /**
     * تخصيص رسائل الخطأ باللغة العربية.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mode.required'                => 'وضع التصفير مطلوب.',
            'mode.string'                  => 'وضع التصفير غير صالح.',
            'mode.in'                      => 'وضع التصفير يجب أن يكون transactions_only أو full.',
            'password.required'            => 'كلمة المرور الحالية مطلوبة لتأكيد التصفير.',
            'password.string'              => 'كلمة المرور غير صالحة.',
            'confirmation_phrase.required' => 'عبارة التأكيد الحرفية مطلوبة.',
            'confirmation_phrase.string'   => 'عبارة التأكيد غير صالحة.',
        ];
    }
}
