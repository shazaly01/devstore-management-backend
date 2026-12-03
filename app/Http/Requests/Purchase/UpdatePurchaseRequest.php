<?php

namespace App\Http\Requests\Purchase;

use App\Models\Purchase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePurchaseRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتعديل هذا المستند، والتحقق من صلاحية الاعتماد في حال تحويل المسودة إلى مؤكدة
     */
    public function authorize(): bool
    {
        $purchase = $this->route('purchase');
        $user = $this->user();

        if (!$user->can('update', $purchase)) {
            return false;
        }

        if ($purchase && $purchase->isDraft() && $this->input('status') === Purchase::STATUS_CONFIRMED) {
            return $user->can('confirm', $purchase);
        }

        return true;
    }

    /**
     * قواعد التحقق الصارمة للبيانات المحدثة لرأس وسطور المشتريات
     */
    public function rules(): array
    {
        $purchase = $this->route('purchase');

        // منع إعادة أي فاتورة مؤكدة إلى وضع المسودة
        $allowedStatuses = ($purchase && $purchase->isConfirmed())
            ? [Purchase::STATUS_CONFIRMED]
            : [Purchase::STATUS_DRAFT, Purchase::STATUS_CONFIRMED];

        return [
            // --- قواعد رأس الفاتورة ---
            'invoice_type'    => ['required', Rule::in(['purchase', 'return'])],
            'status'          => ['nullable', Rule::in($allowedStatuses)],
            'update_pricing'  => ['nullable', 'boolean'],
            'parent_id'       => [
                'nullable',
                Rule::requiredIf($this->invoice_type === 'return'),
                Rule::exists('purchases', 'id')
                    ->where('status', Purchase::STATUS_CONFIRMED)
                    ->whereNull('deleted_at'),
            ],
            'store_id'        => ['required', 'exists:stores,id'],

            // التحقق المشروط من الخزنة في حالة الدفع النقدي والتعديل الجاري
            'treasury_id'     => [
                'nullable',
                Rule::requiredIf($this->payment_type === 'cash'),
                'exists:treasuries,id',
            ],

            // التحقق المشروط من البنك في حالة دفع الشبكة والتعديل الجاري
            'bank_id'         => [
                'nullable',
                Rule::requiredIf($this->payment_type === 'card'),
                'exists:banks,id',
            ],

            'supplier_id'     => ['required', 'exists:suppliers,id'],
            'currency_id'     => ['nullable', 'exists:currencies,id'],
            'exchange_rate'   => ['nullable', 'numeric', 'gt:0'],
            'invoice_date'    => ['required', 'date'],

            // السماح بـ card ضمن الخيارات المعتمدة لطريقة السداد
            'payment_type'    => ['required', Rule::in(['cash', 'card', 'credit'])],

            'subtotal'        => ['required', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_amount'      => ['nullable', 'numeric', 'min:0'],
            'grand_total'     => ['required', 'numeric', 'min:0'],
            'notes'           => ['nullable', 'string', 'max:1000'],

            // --- قواعد مصفوفة السطور المحدثة (Items) ---
            'items'                         => ['required', 'array', 'min:1'],
            'items.*.item_id'               => ['required', 'exists:items,id'],
            'items.*.item_unit_id'          => ['required', 'exists:item_units,id', 'distinct'],
            'items.*.quantity'              => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost'             => ['required', 'numeric', 'min:0'],
            'items.*.foreign_unit_cost'     => ['nullable', 'numeric', 'min:0'],
            'items.*.profit_margin'         => ['nullable', 'numeric', 'min:0'],
            'items.*.min_margin_percentage' => ['nullable', 'numeric', 'min:0'],
            'items.*.selling_price'         => ['nullable', 'numeric', 'min:0'],
            'items.*.expiry_date'           => ['nullable', 'date'],
            'items.*.subtotal'              => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount'       => ['nullable', 'numeric', 'min:0'],
            'items.*.grand_total'           => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * التحقق المنطقي التكميلي: منع انخفاض هامش الربح عن الحد الأدنى المحدد للصنف
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->input('invoice_type') !== 'purchase') {
                return;
            }

            $items = $this->input('items', []);
            if (!is_array($items)) {
                return;
            }

            foreach ($items as $index => $item) {
                $unitCost = (float) ($item['unit_cost'] ?? 0);
                $minMarginRaw = $item['min_margin_percentage'] ?? null;

                if ($unitCost <= 0 || $minMarginRaw === null || $minMarginRaw === '') {
                    continue;
                }

                $minMargin = round((float) $minMarginRaw, 2);
                $profitMargin = round((float) ($item['profit_margin'] ?? 0), 2);

                if ($minMargin > 0 && $profitMargin < $minMargin) {
                    $validator->errors()->add(
                        "items.{$index}.profit_margin",
                        "نسبة الربح ({$profitMargin}%) أقل من الحد الأدنى المسموح به ({$minMargin}%)."
                    );
                }
            }
        });
    }

    /**
     * رسائل خطأ مخصصة واضحة
     */
    public function messages(): array
    {
        return [
            'status.in'           => 'لا يمكن إعادة فاتورة مؤكدة ومرحّلة إلى وضع المسودة.',
            'items.*.quantity.gt' => 'لا يمكن الشراء بكمية صفر؛ يجب أن تكون الكمية أكبر من الصفر.',
            'parent_id.exists'    => 'الفاتورة الأصلية المختارة غير موجودة أو لا تزال في وضع المسودة.',
        ];
    }

    /**
     * تخصيص أسماء الحقول لرسائل الخطأ العربية
     */
    public function attributes(): array
    {
        return [
            'invoice_type'                  => 'نوع الفاتورة',
            'status'                        => 'حالة الفاتورة',
            'update_pricing'                => 'تحديث أسعار وهوامش الأصناف',
            'parent_id'                     => 'الفاتورة الأصلية',
            'store_id'                      => 'المستودع',
            'treasury_id'                   => 'الخزنة المالية',
            'bank_id'                       => 'الحساب البنكي',
            'supplier_id'                   => 'المورد',
            'currency_id'                   => 'العملة',
            'exchange_rate'                 => 'سعر الصرف',
            'invoice_date'                  => 'تاريخ الفاتورة',
            'payment_type'                  => 'طريقة الدفع',
            'grand_total'                   => 'الصافي النهائي',
            'items'                         => 'عناصر الفاتورة',
            'items.*.item_id'               => 'الصنف',
            'items.*.item_unit_id'          => 'وحدة الصنف',
            'items.*.quantity'              => 'الكمية',
            'items.*.unit_cost'             => 'سعر تكلفة الوحدة',
            'items.*.foreign_unit_cost'     => 'التكلفة بالعملة الأجنبية',
            'items.*.profit_margin'         => 'نسبة الربح %',
            'items.*.min_margin_percentage' => 'أقل هامش ربح %',
            'items.*.selling_price'         => 'سعر بيع الوحدة',
            'items.*.expiry_date'           => 'تاريخ الصلاحية',
            'items.*.grand_total'           => 'إجمالي السطر',
        ];
    }
}