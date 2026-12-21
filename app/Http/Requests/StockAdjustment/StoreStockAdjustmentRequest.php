<?php

namespace App\Http\Requests\StockAdjustment;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Setting;
use App\Models\Store;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StoreStockAdjustmentRequest extends FormRequest
{
    /**
     * تفويض الصلاحية بناءً على الـ Policy الحارس للموديل
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', \App\Models\StockAdjustment::class);
    }

    protected function prepareForValidation(): void
    {
        $scopedStoreId = $this->user()?->scopedStoreId();
        if ($scopedStoreId) {
            $this->merge(['store_id' => $scopedStoreId]);
        }
    }

    /**
     * قواعد التحقق الصارمة لبيانات التسوية والكميات بناءً على معمارية المصفوفة السعرية
     */
    public function rules(): array
    {
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);

        $itemUnitRules = ['required', 'exists:item_units,id'];
        if (!$batchesEnabled) {
            $itemUnitRules[] = 'distinct';
        }

        return [
            'store_id'                  => ['required', 'exists:stores,id'],
            'adjustment_date'           => ['required', 'date'],
            'status'                    => ['nullable', 'string', 'in:draft,confirmed'],
            'notes'                     => ['nullable', 'string', 'max:1000'],

            'items'                     => ['required', 'array', 'min:1'],
            'items.*.item_id'           => ['required', 'exists:items,id'],
            'items.*.item_unit_id'      => $itemUnitRules,
            'items.*.item_batch_id'     => ['nullable', 'integer', 'exists:item_batches,id'],
            'items.*.batch_number'      => ['nullable', 'string', 'max:100'],
            'items.*.expiry_date'       => ['nullable', 'date'],

            'items.*.book_quantity'     => ['required', 'numeric'], // الكمية الدفترية بالنظام
            'items.*.physical_quantity' => ['required', 'numeric', 'min:0'], // الكمية الفردية الفعلية لا يمكن أن تكون سالبة
            'items.*.unit_cost'         => ['required', 'numeric', 'min:0'], // تكلفة الصنف الحالية في المصفوفة
        ];
    }

    /**
     * التحقق التكميلي من ربط السطور بالتشغيلات ومنع تكرار نفس التشغيلة بأي وحدة داخل مستند التسوية
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $items = $this->input('items', []);
            if (is_array($items) && !empty($items)) {
                $this->validateWholesaleStoreUnits($validator, $items);
            }

            if (!Setting::get('inventory_enable_batches', false)) {
                return;
            }

            if (!is_array($items) || empty($items)) {
                return;
            }

            $storeId = (int) $this->input('store_id');
            $itemIds = collect($items)->pluck('item_id')->filter()->unique()->all();
            $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');

            $batchIds = collect($items)->pluck('item_batch_id')->filter()->unique()->all();
            $batchesMap = !empty($batchIds)
                ? ItemBatch::whereIn('id', $batchIds)->get()->keyBy('id')
                : collect();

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

                // الأصناف غير الخاضعة للباتش تحتفظ بقيد عدم تكرار الوحدة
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

                $itemBatchId = !empty($row['item_batch_id']) ? (int) $row['item_batch_id'] : null;
                $rawBatch = trim((string) ($row['batch_number'] ?? ''));
                $normalizedBatch = $rawBatch !== '' ? ItemBatch::normalizeBatchNumber($rawBatch) : '';
                $rawExpiry = $row['expiry_date'] ?? null;

                if ($itemBatchId !== null) {
                    /** @var ItemBatch|null $batch */
                    $batch = $batchesMap->get($itemBatchId);
                    if (!$batch || $batch->item_id !== $itemId || ($storeId > 0 && $batch->store_id !== $storeId)) {
                        $validator->errors()->add(
                            "items.{$index}.item_batch_id",
                            'التشغيلة المحددة لا تنتمي لهذا الصنف أو المستودع.'
                        );
                        continue;
                    }

                    // بصمة موحدة للتشغيلة بغض النظر عن وحدة القياس لمنع تضارب الجرد الفعلي
                    $expiryStr = $batch->expiry_date ? $batch->expiry_date->toDateString() : '';
                    $signature = "{$itemId}|{$batch->batch_number}|{$expiryStr}";

                    if (isset($seenBatchSignatures[$signature])) {
                        $validator->errors()->add(
                            "items.{$index}.item_batch_id",
                            "تم تكرار التشغيلة [{$batch->batch_number}] في أكثر من سطر داخل نفس مستند التسوية الجردية."
                        );
                    }
                    $seenBatchSignatures[$signature] = true;
                } else {
                    if ($normalizedBatch === '' || empty($rawExpiry)) {
                        $validator->errors()->add(
                            "items.{$index}.item_batch_id",
                            "يجب تحديد التشغيلة القائمة (أو إدخال رقم التشغيلة وتاريخ الصلاحية للفائض الجديد) للصنف [{$itemModel->name}]."
                        );
                        continue;
                    }

                    try {
                        $expiryStr = Carbon::parse($rawExpiry)->toDateString();
                        $signature = "{$itemId}|{$normalizedBatch}|{$expiryStr}";

                        if (isset($seenBatchSignatures[$signature])) {
                            $validator->errors()->add(
                                "items.{$index}.batch_number",
                                "تم تكرار التشغيلة [{$normalizedBatch}] في أكثر من سطر داخل نفس مستند التسوية الجردية."
                            );
                        }
                        $seenBatchSignatures[$signature] = true;
                    } catch (\Throwable $e) {
                        // تتولى قاعدة date الأساسية تنسيق خطأ التاريخ
                    }
                }
            }
        });
    }

    /**
     * التحقق من التزام سطور التسوية الجردية بوحدة الجملة فقط في المخازن المحددة كـ wholesale_only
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
     * تخصيص أسماء الحقول للغة العربية لتظهر رسائل الفحص بشكل محاسبي دقيق
     */
    public function attributes(): array
    {
        return [
            'store_id'                  => 'المستودع الجاري جرده',
            'adjustment_date'           => 'تاريخ مستند التسوية',
            'notes'                     => 'أسباب التسوية الجردية',
            'items'                     => 'عناصر وأصناف الجرد',
            'items.*.item_id'           => 'الصنف المخزني',
            'items.*.item_unit_id'      => 'وحدة الصنف',
            'items.*.item_batch_id'     => 'تشغيلة الصنف (Batch)',
            'items.*.batch_number'      => 'رقم التشغيلة',
            'items.*.expiry_date'       => 'تاريخ الصلاحية',
            'items.*.book_quantity'     => 'الكمية الدفترية',
            'items.*.physical_quantity' => 'الكمية الفردية الفعلية',
            'items.*.unit_cost'         => 'تكلفة الوحدة',
        ];
    }
}