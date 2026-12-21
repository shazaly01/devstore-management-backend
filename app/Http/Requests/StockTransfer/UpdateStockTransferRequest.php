<?php

namespace App\Http\Requests\StockTransfer;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Services\StockTransferService;
use App\Services\StoreUnitPolicyService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class UpdateStockTransferRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتعديل المستند، وصلاحية الاعتماد عند تحويل مسودة إلى مؤكد
     */
    public function authorize(): bool
    {
        /** @var StockTransfer|null $transfer */
        $transfer = $this->route('stock_transfer');
        $user = $this->user();

        if (!$transfer || !$user->can('update', $transfer)) {
            return false;
        }

        if ($transfer->isDraft() && $this->input('status') === StockTransfer::STATUS_CONFIRMED) {
            return $user->can('confirm', $transfer);
        }

        return true;
    }

    /**
     * الإبقاء على تاريخ السند الأصلي لمنع تعديله، وفرض مخزن الإرسال للمستخدم المقيّد بمخزن
     */
    protected function prepareForValidation(): void
    {
        /** @var StockTransfer|null $transfer */
        $transfer = $this->route('stock_transfer');
        $overrides = [
            'transfer_date' => $transfer && $transfer->transfer_date
                ? $transfer->transfer_date->toDateString()
                : now()->toDateString(),
        ];

        $user = $this->user();
        if ($user && $user->scopedStoreId()) {
            $overrides['from_store_id'] = $user->scopedStoreId();
        }

        $this->merge($overrides);
    }

    /**
     * قواعد التحقق للبيانات المحدثة لرأس وسطور سند التحويل المخزني
     */
    public function rules(): array
    {
        /** @var StockTransfer|null $transfer */
        $transfer = $this->route('stock_transfer');
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);

        // منع إعادة أي سند مؤكد إلى وضع المسودة
        $allowedStatuses = ($transfer && $transfer->isConfirmed())
            ? [StockTransfer::STATUS_CONFIRMED]
            : [StockTransfer::STATUS_DRAFT, StockTransfer::STATUS_CONFIRMED];

        $itemUnitRules = ['required', 'integer', 'exists:item_units,id'];
        if (!$batchesEnabled) {
            $itemUnitRules[] = 'distinct';
        }

        return [
            'transfer_date'          => ['required', 'date'],
            'from_store_id'          => ['required', 'integer', Rule::exists('stores', 'id')->whereNull('deleted_at')],
            'to_store_id'            => ['required', 'integer', Rule::exists('stores', 'id')->whereNull('deleted_at'), 'different:from_store_id'],
            'status'                 => ['nullable', Rule::in($allowedStatuses)],
            'notes'                  => ['nullable', 'string', 'max:2000'],

            'items'                  => ['required', 'array', 'min:1'],
            'items.*.item_id'        => ['required', 'integer', Rule::exists('items', 'id')->whereNull('deleted_at')],
            'items.*.item_unit_id'   => $itemUnitRules,
            'items.*.quantity'       => ['required', 'numeric', 'gt:0'],
            'items.*.item_batch_id'  => ['nullable', 'integer', Rule::exists('item_batches', 'id')->whereNull('deleted_at')],
            'items.*.unit_cost'      => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * التحقق المنطقي المتقدم من المخازن والأصناف والوحدات والتشغيلات عند التعديل
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                /** @var StockTransfer|null $transfer */
                $transfer = $this->route('stock_transfer');
                $fromStoreId = $this->input('from_store_id') ? (int) $this->input('from_store_id') : null;
                $toStoreId = $this->input('to_store_id') ? (int) $this->input('to_store_id') : null;
                $itemsInput = $this->input('items', []);

                if ($fromStoreId && $toStoreId && $fromStoreId !== $toStoreId) {
                    $stores = Store::whereIn('id', [$fromStoreId, $toStoreId])->get()->keyBy('id');
                    $fromStore = $stores->get($fromStoreId);
                    $toStore = $stores->get($toStoreId);

                    if ($fromStore && !$fromStore->is_active && (!$transfer || (int) $transfer->from_store_id !== $fromStoreId)) {
                        $validator->errors()->add('from_store_id', 'المخزن المُرسل غير مفعل حالياً.');
                    }
                    if ($toStore && !$toStore->is_active && (!$transfer || (int) $transfer->to_store_id !== $toStoreId)) {
                        $validator->errors()->add('to_store_id', 'المخزن المستلم غير مفعل حالياً.');
                    }

                    $user = $this->user();
                    $transferService = app(StockTransferService::class);
                    $scope = $transferService->resolveUserTransferScope($user);

                    if (!$scope['is_unscoped'] && $fromStore && $toStore) {
                        if ($scope['store_id'] === null && !empty($scope['cost_center_ids'])) {
                            $hasScopedStores = Store::whereIn('cost_center_id', $scope['cost_center_ids'])->exists();
                            if ($hasScopedStores && !$transferService->userOwnsStore($user, $fromStore)) {
                                $validator->errors()->add(
                                    'from_store_id',
                                    'لا يمكنك إرسال تحويل من مخزن خارج نطاق مركز التكلفة الخاص بك.'
                                );
                            }
                        }

                        $targetStatus = $this->input('status', $transfer?->status ?? StockTransfer::STATUS_CONFIRMED);
                        if (
                            $transfer
                            && $transfer->isDraft()
                            && $targetStatus === StockTransfer::STATUS_CONFIRMED
                            && !$transferService->userOwnsStore($user, $toStore)
                        ) {
                            $validator->errors()->add(
                                'status',
                                'لا يمكن اعتماد تحويل صادر إلى مخزن أو فرع آخر مباشرة؛ يرجى إبقاؤه كمسودة ليؤكد المخزن المستلم استلامه.'
                            );
                        }
                    }
                }

                if (!is_array($itemsInput) || empty($itemsInput)) {
                    return;
                }

                $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
                $itemIds = collect($itemsInput)->pluck('item_id')->filter()->unique()->all();
                $unitIds = collect($itemsInput)->pluck('item_unit_id')->filter()->unique()->all();
                $batchIds = $batchesEnabled
                    ? collect($itemsInput)->pluck('item_batch_id')->filter()->unique()->all()
                    : [];

                $itemsMap = Item::with(['baseUnit', 'units.unit'])->whereIn('id', $itemIds)->get()->keyBy('id');
                $unitsMap = ItemUnit::with('unit')->whereIn('id', $unitIds)->get()->keyBy('id');
                $batchesMap = !empty($batchIds)
                    ? ItemBatch::whereIn('id', $batchIds)->get()->keyBy('id')
                    : collect();

                $fromStoreModel = $fromStoreId ? Store::find($fromStoreId) : null;
                $toStoreModel = $toStoreId ? Store::find($toStoreId) : null;
                $unitPolicy = app(StoreUnitPolicyService::class);

                $seenKeys = [];

                foreach ($itemsInput as $index => $line) {
                    $itemId = !empty($line['item_id']) ? (int) $line['item_id'] : null;
                    $unitId = !empty($line['item_unit_id']) ? (int) $line['item_unit_id'] : null;
                    $batchId = ($batchesEnabled && !empty($line['item_batch_id'])) ? (int) $line['item_batch_id'] : null;

                    $item = $itemId ? $itemsMap->get($itemId) : null;
                    $itemUnit = $unitId ? $unitsMap->get($unitId) : null;

                    if ($item) {
                        if ($item->item_type !== 'product') {
                            $validator->errors()->add(
                                "items.{$index}.item_id",
                                "الصنف ({$item->name}) خدمة غير مخزنية ولا يمكن تحويله بين المخازن."
                            );
                        } elseif ((bool) $item->is_composite) {
                            $validator->errors()->add(
                                "items.{$index}.item_id",
                                "الصنف ({$item->name}) صنف مركّب ولا يملك رصيداً مخزنياً مباشراً للتحويل."
                            );
                        }
                    }

                    if ($item && $itemUnit && (int) $itemUnit->item_id !== (int) $item->id) {
                        $validator->errors()->add(
                            "items.{$index}.item_unit_id",
                            'وحدة القياس المحددة لا تتبع لهذا الصنف.'
                        );
                    } elseif ($item && $itemUnit) {
                        if ($fromStoreModel && $fromStoreModel->wholesale_only) {
                            try {
                                $unitPolicy->assertAllowedUnitForStore($fromStoreModel, $item, $itemUnit, "items.{$index}.item_unit_id");
                            } catch (ValidationException $e) {
                                foreach ($e->errors() as $key => $messages) {
                                    foreach ($messages as $message) {
                                        $validator->errors()->add($key, $message);
                                    }
                                }
                            }
                        }

                        if ($toStoreModel && $toStoreModel->wholesale_only) {
                            $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
                            $baseQty = round((float) ($line['quantity'] ?? 0) * $factor, 4);
                            try {
                                $unitPolicy->assertTransferQtyFitsDestination($toStoreModel, $item, $baseQty, "items.{$index}.quantity");
                            } catch (ValidationException $e) {
                                foreach ($e->errors() as $key => $messages) {
                                    foreach ($messages as $message) {
                                        $validator->errors()->add($key, $message);
                                    }
                                }
                            }
                        }
                    }

                    $usesBatches = $item && $item->usesBatchTracking();

                    if ($usesBatches && $batchId !== null) {
                        $batch = $batchesMap->get($batchId);
                        if (!$batch || (int) $batch->item_id !== (int) $item->id) {
                            $validator->errors()->add(
                                "items.{$index}.item_batch_id",
                                "التشغيلة المحددة للصنف ({$item->name}) غير صحيحة أو لا تنتمي لهذا الصنف."
                            );
                        } elseif ($fromStoreId && (int) $batch->store_id !== $fromStoreId) {
                            $validator->errors()->add(
                                "items.{$index}.item_batch_id",
                                "التشغيلة [{$batch->batch_number}] للصنف ({$item->name}) غير موجودة في المخزن المُرسل."
                            );
                        }
                    }

                    if ($unitId) {
                        $dupKey = $usesBatches
                            ? "{$unitId}:" . ($batchId ?? 'auto')
                            : "{$unitId}:plain";

                        if (isset($seenKeys[$dupKey])) {
                            $validator->errors()->add(
                                "items.{$index}.item_unit_id",
                                $usesBatches
                                    ? 'تم تكرار نفس الصنف والوحدة والتشغيلة في أكثر من سطر. يرجى دمجهما في سطر واحد.'
                                    : 'تم تكرار نفس الصنف والوحدة في أكثر من سطر. يرجى دمجهما في سطر واحد.'
                            );
                        }
                        $seenKeys[$dupKey] = true;
                    }
                }
            },
        ];
    }

    /**
     * رسائل الخطأ المخصصة بالعربية
     */
    public function messages(): array
    {
        return [
            'transfer_date.required'       => 'تاريخ سند التحويل مطلوب.',
            'transfer_date.date'           => 'صيغة تاريخ التحويل غير صالحة.',
            'from_store_id.required'       => 'يجب تحديد المخزن المُرسل.',
            'from_store_id.exists'         => 'المخزن المُرسل غير موجود.',
            'to_store_id.required'         => 'يجب تحديد المخزن المستلم.',
            'to_store_id.exists'           => 'المخزن المستلم غير موجود.',
            'to_store_id.different'        => 'لا يمكن التحويل من المخزن إلى نفسه؛ يرجى اختيار مخزن وجهة مختلف.',
            'status.in'                    => 'لا يمكن إعادة سند التحويل المؤكد إلى وضع المسودة أو استخدام حالة غير صالحة.',
            'items.required'               => 'يجب إضافة صنف واحد على الأقل لإجراء التحويل.',
            'items.min'                    => 'يجب إضافة صنف واحد على الأقل لإجراء التحويل.',
            'items.*.item_id.required'     => 'يجب اختيار الصنف في كل سطر.',
            'items.*.item_id.exists'       => 'أحد الأصناف المحددة غير موجود.',
            'items.*.item_unit_id.required'=> 'يجب تحديد وحدة القياس لكل صنف.',
            'items.*.item_unit_id.exists'  => 'وحدة القياس المحددة غير صالحة.',
            'items.*.item_unit_id.distinct'=> 'لا يمكن تكرار نفس الصنف والوحدة في أكثر من سطر.',
            'items.*.quantity.required'    => 'الكمية مطلوبة لكل سطر.',
            'items.*.quantity.numeric'     => 'يجب أن تكون الكمية رقماً صحيحاً.',
            'items.*.quantity.gt'          => 'يجب أن تكون الكمية المحوّلة أكبر من صفر.',
            'items.*.item_batch_id.exists' => 'التشغيلة المحددة غير موجودة.',
        ];
    }
}
