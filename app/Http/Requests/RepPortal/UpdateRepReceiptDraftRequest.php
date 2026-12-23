<?php

namespace App\Http\Requests\RepPortal;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * تعديل مسودة تحصيل المندوب قبل تأكيد المحاسب (العميل ثابت، والمتاح: الفاتورة والمبلغ والطريقة والملاحظات)
 */
class UpdateRepReceiptDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        $voucher = $this->route('voucher');

        return $voucher !== null && ($this->user()?->can('manageAsRepresentative', $voucher) ?? false);
    }

    public function rules(): array
    {
        return [
            'target_sale_id' => ['nullable', 'integer', Rule::exists('sales', 'id')->whereNull('deleted_at')],
            'amount'         => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'payment_method' => ['required', Rule::in(['cash', 'bank'])],
            'notes'          => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'target_sale_id' => 'الفاتورة',
            'amount'         => 'المبلغ',
            'payment_method' => 'طريقة الدفع',
            'notes'          => 'الملاحظات',
        ];
    }
}
