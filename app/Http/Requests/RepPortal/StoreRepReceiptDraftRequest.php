<?php

namespace App\Http\Requests\RepPortal;

use App\Models\Voucher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * مسودة تحصيل من تطبيق المندوب: لا يُقبل من المدخلات أي حساب أو خزينة أو مندوب،
 * فكل ذلك يُستنتج في الخادم من المستخدم المسجّل والعميل والفاتورة.
 */
class StoreRepReceiptDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createAsRepresentative', Voucher::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'uuid'           => ['required', 'uuid'],
            'customer_id'    => ['required', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'target_sale_id' => ['nullable', 'integer', Rule::exists('sales', 'id')->whereNull('deleted_at')],
            'amount'         => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'payment_method' => ['required', Rule::in(['cash', 'bank'])],
            'notes'          => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'uuid'           => 'معرّف الطلب',
            'customer_id'    => 'العميل',
            'target_sale_id' => 'الفاتورة',
            'amount'         => 'المبلغ',
            'payment_method' => 'طريقة الدفع',
            'notes'          => 'الملاحظات',
        ];
    }
}
