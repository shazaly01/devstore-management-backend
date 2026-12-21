<?php

namespace App\Http\Requests\OpeningStock;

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

class OpeningStockRequest extends FormRequest
{
    /**
     * تحديد ما إذا كان المستخدم مخولاً لإتمام هذا الطلب
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $scopedStoreId = $this->user()?->scopedStoreId();
        if ($scopedStoreId) {
            $this->merge(['store_id' => $scopedStoreId]);
        }
    }

    /**
     * القواعد الصارمة للتحقق من صحة مدخلات بضاعة أول المدة
     */
    public function rules(): array
    {
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);

        $itemUnitRules = ['required', 'integer', 'exists:item_units,id'];
        if (!$batchesEnabled) {
            $itemUnitRules[] = 'distinct';
        }

        return [
            'store_id'              => ['required', 'integer', 'exists:stores,id'],
            'opening_date'          => ['required', 'date'],
            'status'                => ['nullable', 'string', 'in:draft,confirmed'],
            'notes'                 => ['nullable', 'string', 'max:1000'],

            // التحقق من شبكة الأصناف الممررة بناءً على البنية العالمية الجديدة
            'items'                 => ['required', 'array', 'min:1'],
            'items.*.item_id'       => ['required', 'integer', 'exists:items,id'],
            'items.*.item_unit_id'  => $itemUnitRules,
            'items.*.item_batch_id' => ['nullable', 'integer', 'exists:item_batches,id'],
            'items.*.batch_number'  => ['nullable', 'string', 'max:100'],
            'items.*.expiry_date'   => ['nullable', 'date'],

            'items.*.quantity'      => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost'     => ['required', 'numeric', 'gte:0'],
        ];
    }

    /**
     * التحقق المنطقي التكميلي للتشغيلات وتواريخ الصلاحية عند تفعيل نظام الباتش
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

            $itemIds = collect($items)->pluck('item_id')->filter()->unique()->all();
            $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');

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

                // الأصناف غير الخاضعة للباتش تحتفظ بقيد منع تكرار الوحدة في نفس المستند
                if (!$itemModel->usesBatchTracking()) {
                    if ($itemUnitId > 0) {
                        if (isset($seenNonBatchUnits[$itemUnitId])) {
                            $validator->errors()->add(
                                "items.{$index}.item_unit_id",
                                'تم تكرار وحدة الصنف في أكثر من سطر، يرجى تجميع الكميات لنفس الوحدة في سطر واحد.'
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

                if ($normalizedBatch === '') {
                    $validator->errors()->add(
                        "items.{$index}.batch_number",
                        "رقم التشغيلة (Batch Number) إلزامي للرصيد الافتتاحي للصنف [{$itemModel->name}]."
                    );
                }

                if (empty($rawExpiry)) {
                    $validator->errors()->add(
                        "items.{$index}.expiry_date",
                        "تاريخ الصلاحية إلزامي للرصيد الافتتاحي للصنف [{$itemModel->name}]."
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
            }
        });
    }

    /**
     * التحقق من التزام سطور بضاعة أول المدة بوحدة الجملة فقط في المخازن المحددة كـ wholesale_only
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
     * تخصيص رسائل الخطأ لتظهر بلغة عربية محاسبية واضحة
     */
    public function messages(): array
    {
        return [
            'store_id.required'             => 'يجب تحديد المستودع المستهدف لحقن البضاعة الافتتاحية.',
            'store_id.exists'               => 'المستودع المحدد غير موجود بنظام اللوجستيات لدينا.',
            'opening_date.required'         => 'تاريخ إدخال الرصيد الافتتاحي إلزامي لتأريخ الحركات الجردية.',
            'items.required'                => 'لا يمكن حفظ مستند بضاعة أول المدة فارغاً بدون أسطر أصناف.',
            'items.*.item_id.required'      => 'معرف الصنف مطلوب في السطر.',
            'items.*.item_id.exists'        => 'الصنف المحدد غير موجود في شجرة الأصناف.',
            'items.*.item_unit_id.required' => 'يجب تحديد وحدة القياس الخاصة بالصنف في السطر.',
            'items.*.item_unit_id.exists'   => 'وحدة القياس الممررة غير معرفة في مصفوفة الصنف الحالي.',
            'items.*.item_unit_id.distinct' => 'تم تكرار وحدة الصنف في أكثر من سطر، يرجى تجميع الكميات لنفس الوحدة في سطر واحد.',
            'items.*.item_batch_id.exists'  => 'التشغيلة (Batch) المحددة غير موجودة في النظام.',
            'items.*.expiry_date.date'      => 'صيغة تاريخ الصلاحية غير صحيحة.',
            'items.*.quantity.required'     => 'الكمية الجردية مطلوبة لكل سطر صنف.',
            'items.*.quantity.gt'           => 'يجب أن تكون الكمية الافتتاحية أكبر من الصفر الصريح.',
            'items.*.unit_cost.required'    => 'تكلفة الوحدة مطلوبة لاحتساب التقييم المخزني والقيد المالي.',
            'items.*.unit_cost.gte'         => 'تكلفة الصنف الافتتاحية لا يمكن أن تكون قيمة سالبة.',
        ];
    }
}