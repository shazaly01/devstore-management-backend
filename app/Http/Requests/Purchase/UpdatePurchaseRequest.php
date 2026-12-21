<?php

namespace App\Http\Requests\Purchase;

use App\Models\CostCenter;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\Store;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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

    protected function prepareForValidation(): void
    {
        $user = $this->user();
        if (!$user) {
            return;
        }

        $overrides = [];

        if ($user->scopedCostCenterId()) {
            $overrides['cost_center_id'] = $user->resolveDefaultCostCenterId();
        } elseif ($this->input('invoice_type') === 'return' && !$this->filled('cost_center_id') && $this->filled('parent_id')) {
            $parentPurchase = Purchase::find($this->input('parent_id'));
            if ($parentPurchase && $parentPurchase->cost_center_id) {
                $overrides['cost_center_id'] = $parentPurchase->cost_center_id;
            }
        }

        if ($user->scopedStoreId()) {
            $overrides['store_id'] = $user->scopedStoreId();
        }

        if ($user->scopedTreasuryId() && ($this->input('payment_type') === 'cash' || $this->filled('treasury_id'))) {
            $overrides['treasury_id'] = $user->scopedTreasuryId();
        }

        if ($user->scopedBankId() && ($this->input('payment_type') === 'card' || $this->filled('bank_id'))) {
            $overrides['bank_id'] = $user->scopedBankId();
        }

        if (!empty($overrides)) {
            $this->merge($overrides);
        }
    }

    /**
     * قواعد التحقق الصارمة للبيانات المحدثة لرأس وسطور المشتريات
     */
    public function rules(): array
    {
        $purchase = $this->route('purchase');
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);

        // منع إعادة أي فاتورة مؤكدة إلى وضع المسودة
        $allowedStatuses = ($purchase && $purchase->isConfirmed())
            ? [Purchase::STATUS_CONFIRMED]
            : [Purchase::STATUS_DRAFT, Purchase::STATUS_CONFIRMED];

        $itemUnitRules = ['required', 'exists:item_units,id'];
        if (!$batchesEnabled) {
            $itemUnitRules[] = 'distinct';
        }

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
            'cost_center_id'  => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],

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
            'items.*.item_unit_id'          => $itemUnitRules,
            'items.*.item_batch_id'         => ['nullable', 'integer', 'exists:item_batches,id'],
            'items.*.batch_number'          => ['nullable', 'string', 'max:100'],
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
     * التحقق المنطقي التكميلي:
     * 1. منع انخفاض هامش الربح عن الحد الأدنى المحدد للصنف
     * 2. التحقق من بيانات التشغيلات (Batches) ومنع التكرار عند تفعيل الميزة
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $user = $this->user();
            if ($this->filled('cost_center_id')) {
                $costCenter = CostCenter::find($this->input('cost_center_id'));
                if ($costCenter && !$costCenter->is_active) {
                    $validator->errors()->add('cost_center_id', 'مركز التكلفة المحدد غير مفعل حالياً.');
                } elseif ($costCenter && $costCenter->hasChildren()) {
                    $validator->errors()->add('cost_center_id', 'لا يمكن الربط المباشر بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.');
                }
            } elseif ($user && $user->scopedCostCenterId()) {
                $validator->errors()->add('cost_center_id', 'مركز التكلفة المعيّن لحسابك غير مفعل أو غير صالح للربط المباشر.');
            } elseif (CostCenter::hasActiveLeafCenters()) {
                $validator->errors()->add('cost_center_id', 'يجب تحديد مركز التكلفة.');
            }

            if ($this->input('invoice_type') === 'return' && $this->filled('parent_id') && $user) {
                $parentPurchase = Purchase::find($this->input('parent_id'));
                if ($parentPurchase) {
                    $scopedCcId = $user->scopedCostCenterId();
                    if ($scopedCcId && (int) $parentPurchase->cost_center_id !== $scopedCcId) {
                        $validator->errors()->add('parent_id', 'لا يمكنك عمل مرتجع لفاتورة مشتريات تابعة لمركز تكلفة آخر.');
                    }
                    $scopedStoreId = $user->scopedStoreId();
                    if ($scopedStoreId && (int) $parentPurchase->store_id !== $scopedStoreId) {
                        $validator->errors()->add('parent_id', 'لا يمكنك عمل مرتجع لفاتورة مشتريات تابعة لمخزن آخر.');
                    }
                }
            }

            $items = $this->input('items', []);
            if (!is_array($items) || empty($items)) {
                return;
            }

            $invoiceType = $this->input('invoice_type');

            // 1. فحص الحد الأدنى لهامش الربح في فواتير المشتريات
            if ($invoiceType === 'purchase') {
                foreach ($items as $index => $item) {
                    $unitCost = (float) ($item['unit_cost'] ?? 0);
                    $minMarginRaw = $item['min_margin_percentage'] ?? null;

                    if ($unitCost <= 0 || $minMarginRaw === null || $minMarginRaw === '') {
                        continue;
                    }

                    $minMargin = round((float) $minMarginRaw, 2);
                    $profitMargin = round((float) ($item['profit_margin'] ?? 0), 2);

                    if ($minMargin > 0 && $profitMargin < $minMargin) {
                        $minAllowedPrice = round($unitCost * (1 + ($minMargin / 100)), 2);
                        $sellingPriceRaw = $item['selling_price'] ?? null;
                        $sellingPrice = ($sellingPriceRaw !== null && $sellingPriceRaw !== '')
                            ? round((float) $sellingPriceRaw, 2)
                            : round($unitCost * (1 + ($profitMargin / 100)), 2);
                        $formattedMinPrice = rtrim(rtrim(number_format($minAllowedPrice, 2, '.', ','), '0'), '.');
                        $formattedSellingPrice = rtrim(rtrim(number_format($sellingPrice, 2, '.', ','), '0'), '.');

                        $validator->errors()->add(
                            "items.{$index}.profit_margin",
                            "سعر البيع ({$formattedSellingPrice}) بنسبة ربح ({$profitMargin}%) أقل من الحد الأدنى المسموح به: {$formattedMinPrice} ({$minMargin}%)."
                        );
                    }
                }
            }

            // 1.5. فرض أكبر وحدة قياس داخل مخازن الجملة فقط (يعمل قبل شرط الباتشات)
            $this->validateWholesaleStoreUnits($validator, $items);

            // 2. فحص قواعد التشغيلات وتواريخ الصلاحية عند تفعيل نظام الباتش
            if (!Setting::get('inventory_enable_batches', false)) {
                return;
            }

            $itemIds = collect($items)->pluck('item_id')->filter()->unique()->all();
            $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');

            $batchIds = collect($items)->pluck('item_batch_id')->filter()->unique()->all();
            $batchesMap = !empty($batchIds)
                ? ItemBatch::whereIn('id', $batchIds)->get()->keyBy('id')
                : collect();

            $storeId = (int) $this->input('store_id');
            $seenNonBatchUnits = [];
            $seenBatchSignatures = [];

            foreach ($items as $index => $row) {
                $itemId = (int) ($row['item_id'] ?? 0);
                $itemUnitId = (int) ($row['item_unit_id'] ?? 0);
                /** @var Item|null $itemModel */
                $itemModel = $itemsMap->get($itemId);

                if (!$itemModel) {
                    continue;
                }

                // الأصناف غير الخاضعة للباتش تحتفظ بقيد عدم تكرار الوحدة في نفس الفاتورة
                if (!$itemModel->usesBatchTracking()) {
                    if ($itemUnitId > 0) {
                        if (isset($seenNonBatchUnits[$itemUnitId])) {
                            $validator->errors()->add(
                                "items.{$index}.item_unit_id",
                                'تم تكرار وحدة الصنف في أكثر من سطر؛ يرجى دمج الكمية في سطر واحد.'
                            );
                        }
                        $seenNonBatchUnits[$itemUnitId] = true;
                    }
                    continue;
                }

                $rawBatchNumber = trim((string) ($row['batch_number'] ?? ''));
                $normalizedBatch = $rawBatchNumber !== ''
                    ? ItemBatch::normalizeBatchNumber($rawBatchNumber)
                    : '';
                $rawExpiry = $row['expiry_date'] ?? null;
                $itemBatchId = !empty($row['item_batch_id']) ? (int) $row['item_batch_id'] : null;

                if ($invoiceType === 'purchase') {
                    if ($normalizedBatch === '') {
                        $validator->errors()->add(
                            "items.{$index}.batch_number",
                            "رقم التشغيلة (Batch Number) إلزامي للصنف [{$itemModel->name}]."
                        );
                    }

                    if (empty($rawExpiry)) {
                        $validator->errors()->add(
                            "items.{$index}.expiry_date",
                            "تاريخ الصلاحية إلزامي للصنف [{$itemModel->name}]."
                        );
                    }

                    if ($normalizedBatch !== '' && !empty($rawExpiry) && $itemId > 0) {
                        try {
                            $expiryStr = Carbon::parse($rawExpiry)->toDateString();
                            $signature = "{$itemId}|{$normalizedBatch}|{$expiryStr}";

                            if (isset($seenBatchSignatures[$signature])) {
                                $validator->errors()->add(
                                    "items.{$index}.batch_number",
                                    "تم تكرار التشغيلة [{$normalizedBatch}] لنفس الصنف وتاريخ الصلاحية في أكثر من سطر؛ يرجى دمج الكمية في سطر واحد."
                                );
                            }
                            $seenBatchSignatures[$signature] = true;
                        } catch (\Throwable $e) {
                            // تتولى قاعدة date الأساسية تنسيق خطأ التاريخ غير الصالح
                        }
                    }
                } else {
                    if ($itemBatchId !== null) {
                        /** @var ItemBatch|null $batch */
                        $batch = $batchesMap->get($itemBatchId);
                        if (!$batch || $batch->item_id !== $itemId || ($storeId > 0 && $batch->store_id !== $storeId)) {
                            $validator->errors()->add(
                                "items.{$index}.item_batch_id",
                                'التشغيلة المحددة للمرتجع لا تنتمي لهذا الصنف أو المستودع.'
                            );
                        } else {
                            $expiryStr = $batch->expiry_date ? $batch->expiry_date->toDateString() : '';
                            $signature = "{$itemId}|{$batch->batch_number}|{$expiryStr}";
                            if (isset($seenBatchSignatures[$signature])) {
                                $validator->errors()->add(
                                    "items.{$index}.item_batch_id",
                                    "تم تكرار التشغيلة [{$batch->batch_number}] في أكثر من سطر بالمرتجع؛ يرجى دمج الكمية في سطر واحد."
                                );
                            }
                            $seenBatchSignatures[$signature] = true;
                        }
                    } else {
                        if ($normalizedBatch === '' || empty($rawExpiry)) {
                            $validator->errors()->add(
                                "items.{$index}.batch_number",
                                "يجب تحديد التشغيلة (أو إدخال رقم التشغيلة وتاريخ الصلاحية) لمرتجع الصنف [{$itemModel->name}]."
                            );
                        } else {
                            try {
                                $expiryStr = Carbon::parse($rawExpiry)->toDateString();
                                $signature = "{$itemId}|{$normalizedBatch}|{$expiryStr}";
                                if (isset($seenBatchSignatures[$signature])) {
                                    $validator->errors()->add(
                                        "items.{$index}.batch_number",
                                        "تم تكرار التشغيلة [{$normalizedBatch}] في أكثر من سطر بالمرتجع؛ يرجى دمج الكمية في سطر واحد."
                                    );
                                }
                                $seenBatchSignatures[$signature] = true;
                            } catch (\Throwable $e) {
                                // تتولى قاعدة date الأساسية تنسيق خطأ التاريخ غير الصالح
                            }
                        }
                    }
                }
            }
        });
    }

    /**
     * التحقق من التزام سطور فاتورة المشتريات بوحدة الجملة فقط في المخازن المحددة كـ wholesale_only
     */
    protected function validateWholesaleStoreUnits(Validator $validator, array $items): void
    {
        $storeId = (int) $this->input('store_id');
        if ($storeId <= 0) {
            return;
        }

        $store = Store::find($storeId);
        if (!$store || !$store->wholesale_only) {
            return;
        }

        $policy = app(StoreUnitPolicyService::class);
        $itemIds = collect($items)->pluck('item_id')->filter()->unique()->all();
        $unitIds = collect($items)->pluck('item_unit_id')->filter()->unique()->all();

        $itemsMap = Item::with(['baseUnit', 'units.unit'])->whereIn('id', $itemIds)->get()->keyBy('id');
        $unitsMap = ItemUnit::with('unit')->whereIn('id', $unitIds)->get()->keyBy('id');

        foreach ($items as $index => $row) {
            $item = $itemsMap->get((int) ($row['item_id'] ?? 0));
            $itemUnit = $unitsMap->get((int) ($row['item_unit_id'] ?? 0));
            if (!$item || !$itemUnit || (int) $itemUnit->item_id !== (int) $item->id) {
                continue;
            }

            try {
                $policy->assertAllowedUnitForStore($store, $item, $itemUnit, "items.{$index}.item_unit_id");
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($key, $message);
                    }
                }
            }
        }
    }

    /**
     * رسائل خطأ مخصصة واضحة
     */
    public function messages(): array
    {
        return [
            'status.in'                    => 'لا يمكن إعادة فاتورة مؤكدة ومرحّلة إلى وضع المسودة.',
            'items.*.quantity.gt'          => 'لا يمكن الشراء بكمية صفر؛ يجب أن تكون الكمية أكبر من الصفر.',
            'parent_id.exists'             => 'الفاتورة الأصلية المختارة غير موجودة أو لا تزال في وضع المسودة.',
            'items.*.item_batch_id.exists' => 'التشغيلة (Batch) المحددة غير موجودة في النظام.',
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
            'items.*.item_batch_id'         => 'تشغيلة الصنف (Batch)',
            'items.*.batch_number'          => 'رقم التشغيلة (Batch Number)',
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