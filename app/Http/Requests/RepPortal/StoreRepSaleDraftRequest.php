<?php

namespace App\Http\Requests\RepPortal;

use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * مسودة فاتورة من تطبيق المندوب: يُقبل الصنف والوحدة والكمية فقط،
 * أما الأسعار والإجماليات والمخزن والمندوب فتُحسب في الخادم ولا تُقبل من المدخلات.
 */
class StoreRepSaleDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createAsRepresentative', Sale::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'uuid'        => ['required', 'uuid'],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            ...self::linesRules(),
        ];
    }

    /**
     * قواعد السطور ونوع الدفع المشتركة بين الإنشاء والمعاينة والتعديل
     *
     * @return array<string, mixed>
     */
    public static function linesRules(): array
    {
        return [
            'payment_type'         => ['required', Rule::in(['credit', 'cash'])],
            'notes'                => ['nullable', 'string', 'max:500'],
            'items'                => ['required', 'array', 'min:1', 'max:100'],
            'items.*.item_id'      => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'items.*.item_unit_id' => ['required', 'integer', 'distinct:strict', Rule::exists('item_units', 'id')->whereNull('deleted_at')],
            'items.*.quantity'     => ['required', 'numeric', 'gt:0', 'max:999999'],
        ];
    }

    public function attributes(): array
    {
        return [
            'uuid'                 => 'معرّف الطلب',
            'customer_id'          => 'العميل',
            'payment_type'         => 'نوع الدفع',
            'notes'                => 'الملاحظات',
            'items'                => 'الأصناف',
            'items.*.item_id'      => 'الصنف',
            'items.*.item_unit_id' => 'الوحدة',
            'items.*.quantity'     => 'الكمية',
        ];
    }

    public function messages(): array
    {
        return [
            'items.required'                => 'أضف صنفاً واحداً على الأقل.',
            'items.min'                     => 'أضف صنفاً واحداً على الأقل.',
            'items.*.item_unit_id.distinct' => 'الصنف بنفس الوحدة مكرر في الطلب.',
        ];
    }
}
