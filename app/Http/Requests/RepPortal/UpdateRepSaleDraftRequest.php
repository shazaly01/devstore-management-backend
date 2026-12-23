<?php

namespace App\Http\Requests\RepPortal;

use Illuminate\Foundation\Http\FormRequest;

/**
 * تعديل مسودة فاتورة المندوب قبل اعتمادها (العميل ثابت، والمتاح: الأصناف ونوع الدفع والملاحظات)
 */
class UpdateRepSaleDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        $sale = $this->route('sale');

        return $sale !== null && ($this->user()?->can('manageAsRepresentative', $sale) ?? false);
    }

    public function rules(): array
    {
        return StoreRepSaleDraftRequest::linesRules();
    }

    public function attributes(): array
    {
        return (new StoreRepSaleDraftRequest())->attributes();
    }

    public function messages(): array
    {
        return (new StoreRepSaleDraftRequest())->messages();
    }
}
