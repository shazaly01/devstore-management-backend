<?php

namespace App\Http\Requests\RepPortal;

use Illuminate\Validation\Rule;

/**
 * معاينة مسودة الفاتورة قبل الإرسال: نفس قواعد الإنشاء بدون معرّف الطلب،
 * (المسودات بلا أثر مخزني، لذلك لا يلزم استثناء المسودة الجاري تعديلها).
 */
class PreviewRepSaleDraftRequest extends StoreRepSaleDraftRequest
{
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            ...self::linesRules(),
        ];
    }
}
