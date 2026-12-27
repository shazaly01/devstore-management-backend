<?php

namespace App\Http\Requests\Sale;

use App\Models\CostCenter;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class UpdateSaleRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتعديل المستند والتحقق من صلاحية الاعتماد عند تحويل المسودة إلى مؤكدة
     */
    public function authorize(): bool
    {
        $sale = $this->route('sale');
        $user = $this->user();

        if (!$sale || !$user->can('update', $sale)) {
            return false;
        }

        if ($sale->isDraft() && $this->input('status') === Sale::STATUS_CONFIRMED) {
            return $user->can('confirm', $sale);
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

        if (!empty($user->cost_center_id)) {
            $overrides['cost_center_id'] = $user->resolveDefaultCostCenterId();
        } elseif ($this->input('invoice_type') === 'return' && !$this->filled('cost_center_id') && $this->filled('parent_id')) {
            $parentSale = Sale::find($this->input('parent_id'));
            if ($parentSale && $parentSale->cost_center_id) {
                $overrides['cost_center_id'] = $parentSale->cost_center_id;
            }
        }

        if (!empty($user->store_id)) {
            $overrides['store_id'] = (int) $user->store_id;
        }

        if (!empty($user->treasury_id)) {
            $usesTreasury = $this->usesSplitPaymentAmounts()
                ? $this->paymentAmountIsPositive('cash_amount')
                : $this->input('payment_type') === 'cash';

            if ($usesTreasury || $this->filled('treasury_id')) {
                $overrides['treasury_id'] = (int) $user->treasury_id;
            }
        }

        if (!empty($user->bank_id)) {
            $usesBank = $this->usesSplitPaymentAmounts()
                ? $this->paymentAmountIsPositive('bank_amount')
                : $this->input('payment_type') === 'card';

            if ($usesBank || $this->filled('bank_id')) {
                $overrides['bank_id'] = (int) $user->bank_id;
            }
        }

        if (!empty($overrides)) {
            $this->merge($overrides);
        }
    }

    /**
     * قواعد التحقق لتحديث رأس وسطور المبيعات
     */
    public function rules(): array
    {
        $sale = $this->route('sale');
        $allowedStatuses = ($sale && $sale->isConfirmed())
            ? [Sale::STATUS_CONFIRMED]
            : [Sale::STATUS_DRAFT, Sale::STATUS_CONFIRMED];

        $effectiveStatus = $this->input('status', $sale?->status ?? Sale::STATUS_CONFIRMED);

        return [
            // --- قواعد رأس الفاتورة ---
            'invoice_type'       => ['required', Rule::in(['sale', 'return'])],
            'status'             => ['nullable', Rule::in($allowedStatuses)],
            'source'             => ['nullable', Rule::in([Sale::SOURCE_WEB, Sale::SOURCE_WHATSAPP])],
            'parent_id'          => [
                'nullable',
                Rule::requiredIf($this->invoice_type === 'return'),
                Rule::exists('sales', 'id')
                    ->where('status', Sale::STATUS_CONFIRMED)
                    ->whereNull('deleted_at'),
            ],
            'store_id'           => ['required', 'exists:stores,id'],
            'cost_center_id'     => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],

            // الفاتورة القديمة: تعتمد شروط الخزينة والبنك على payment_type (ومعفاة عند إبقاء الفاتورة مسودة).
            // الفاتورة الجديدة المرسلة بمبالغ منفصلة: تعتمد الشروط على المبلغ المستخدم فعلياً.
            'treasury_id'        => [
                Rule::requiredIf(fn () => $effectiveStatus !== Sale::STATUS_DRAFT
                    && ($this->usesSplitPaymentAmounts()
                        ? $this->paymentAmountIsPositive('cash_amount')
                        : $this->payment_type === 'cash')),
                'nullable',
                'exists:treasuries,id'
            ],
            'bank_id'            => [
                Rule::requiredIf(fn () => $effectiveStatus !== Sale::STATUS_DRAFT
                    && ($this->usesSplitPaymentAmounts()
                        ? $this->paymentAmountIsPositive('bank_amount')
                        : $this->payment_type === 'card')),
                'nullable',
                'exists:banks,id'
            ],

            'customer_id'                  => ['required', 'exists:customers,id'],
            'sales_representative_id'      => ['nullable', 'integer', Rule::exists('sales_representatives', 'id')->whereNull('deleted_at')],
            'collection_representative_id' => ['nullable', 'integer', Rule::exists('sales_representatives', 'id')->whereNull('deleted_at')],
            'invoice_date'                 => ['required', 'date'],

            // تُبقى طريقة الدفع لأجل التوافق مع الفواتير والطلبات القديمة.
            'payment_type'       => ['required', Rule::in(['cash', 'card', 'credit'])],

            // مبلغَا الدفع اختياريان لقبول الطلبات القديمة التي لا ترسلهما.
            'cash_amount'        => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'bank_amount'        => ['sometimes', 'nullable', 'numeric', 'min:0'],

            'subtotal'           => ['required', 'numeric', 'min:0'],
            'discount_amount'    => ['nullable', 'numeric', 'min:0'],
            'tax_amount'         => ['nullable', 'numeric', 'min:0'],
            'grand_total'        => ['required', 'numeric', 'min:0'],
            'notes'              => ['nullable', 'string', 'max:1000'],
            'customer_name_text' => ['nullable', 'string', 'max:255'],
            'print_item_codes'   => ['sometimes', 'boolean'],

            // --- قواعد جدول الأقساط الاختيارية (تُفعّل فقط عند تفعيل النظام ووجود رصيد آجل) ---
            'installments'            => ['nullable', 'array', 'max:60'],
            'installments.*.due_date' => ['required_with:installments', 'date'],
            'installments.*.amount'   => ['required_with:installments', 'numeric', 'gt:0'],
            'installments.*.label'    => ['nullable', 'string', 'max:50'],
            'installments.*.notes'    => ['nullable', 'string', 'max:500'],

            // --- قواعد مصفوفة السطور ---
            'items'                    => ['required', 'array', 'min:1'],
            'items.*.item_id'          => ['required', 'exists:items,id'],
            'items.*.item_unit_id'     => ['required', 'exists:item_units,id'],
            'items.*.item_batch_id'    => ['nullable', 'integer', 'exists:item_batches,id'],
            'items.*.batch_number'     => ['nullable', 'string', 'max:100'],
            'items.*.expiry_date'      => ['nullable', 'date'],
            'items.*.quantity'         => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price'       => ['required', 'numeric', 'min:0'],
            'items.*.subtotal'         => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount'  => ['nullable', 'numeric', 'min:0'],
            'items.*.grand_total'      => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * التحقق المتقدم من صلاحية الخصم وكميات المرتجعات ومجموع مبالغ الدفع وقواعد التشغيلات والأقساط
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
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

            if ($this->filled('sales_representative_id') && Setting::get('sales_enable_representatives', false)) {
                $currentSaleForRep = $this->route('sale');
                $incomingRepId = (int) $this->input('sales_representative_id');
                if (!$currentSaleForRep || (int) $currentSaleForRep->sales_representative_id !== $incomingRepId) {
                    $rep = SalesRepresentative::find($incomingRepId);
                    if ($rep && !$rep->is_active) {
                        $validator->errors()->add('sales_representative_id', 'مندوب المبيعات المحدد غير مفعل حالياً.');
                    }
                }
            }

            if ($this->filled('collection_representative_id') && Setting::get('sales_enable_representatives', false)) {
                $currentSaleForCollector = $this->route('sale');
                $incomingCollectorId = (int) $this->input('collection_representative_id');
                if (!$currentSaleForCollector || (int) $currentSaleForCollector->collection_representative_id !== $incomingCollectorId) {
                    $collectorRep = SalesRepresentative::find($incomingCollectorId);
                    if ($collectorRep && !$collectorRep->is_active) {
                        $validator->errors()->add('collection_representative_id', 'مندوب التحصيل المحدد غير مفعل حالياً.');
                    }
                }
            }

            $this->validateDiscountPermission($validator);
            $this->validatePaymentSplit($validator);
            $this->validateInstallments($validator);

            $items = $this->input('items', []);
            if (empty($items) || !is_array($items)) {
                return;
            }

            $parentId = $this->input('parent_id');
            $invoiceType = $this->input('invoice_type');
            $currentSale = $this->route('sale');

            // الرقابة الصارمة أثناء تعديل مستند المرتجع
            if ($invoiceType === 'return' && $parentId && $currentSale) {
                $parentSale = Sale::with('items')->find($parentId);

                if ($parentSale) {
                    if ($user) {
                        $scopedCcId = $user->scopedCostCenterId();
                        if ($scopedCcId && (int) $parentSale->cost_center_id !== $scopedCcId) {
                            $validator->errors()->add('parent_id', 'لا يمكنك عمل مرتجع لفاتورة مبيعات تابعة لمركز تكلفة آخر.');
                        }
                        $scopedStoreId = $user->scopedStoreId();
                        if ($scopedStoreId && (int) $parentSale->store_id !== $scopedStoreId) {
                            $validator->errors()->add('parent_id', 'لا يمكنك عمل مرتجع لفاتورة مبيعات تابعة لمخزن آخر.');
                        }
                    }

                    // جلب المرتجعات السابقة المؤكدة مع استبعاد المرتجع الحالي من الحساب
                    $previousReturns = Sale::where('parent_id', $parentId)
                        ->where('invoice_type', 'return')
                        ->where('status', Sale::STATUS_CONFIRMED)
                        ->where('id', '!=', $currentSale->id)
                        ->with('items')
                        ->get();

                    // تجميع إجمالي الكميات الأصلية المتاحة بالفاتورة الأم
                    $originalTotals = [];
                    foreach ($parentSale->items as $pItem) {
                        $key = $pItem->item_id . '-' . $pItem->item_unit_id;
                        if (!isset($originalTotals[$key])) {
                            $originalTotals[$key] = [
                                'quantity' => 0.00,
                            ];
                        }
                        $originalTotals[$key]['quantity'] += (float) $pItem->quantity;
                    }

                    // تجميع إجمالي ما تم إرجاعه في المرتجعات الأخرى فقط
                    $returnedTotals = [];
                    foreach ($previousReturns as $prevReturn) {
                        foreach ($prevReturn->items as $rItem) {
                            $key = $rItem->item_id . '-' . $rItem->item_unit_id;
                            if (!isset($returnedTotals[$key])) {
                                $returnedTotals[$key] = [
                                    'quantity' => 0.00,
                                ];
                            }
                            $returnedTotals[$key]['quantity'] += (float) $rItem->quantity;
                        }
                    }

                    // مقارنة كميات المرتجع الحالي بالكمية المتبقية القابلة للإرجاع
                    foreach ($items as $index => $item) {
                        $itemId = $item['item_id'] ?? null;
                        $itemUnitId = $item['item_unit_id'] ?? null;
                        $key = $itemId . '-' . $itemUnitId;

                        // التحقق من أن الصنف موجود في الفاتورة الأصلية
                        if (!isset($originalTotals[$key])) {
                            $validator->errors()->add(
                                "items.{$index}.item_id",
                                'هذا الصنف غير موجود في سطور فاتورة المبيعات الأصلية المرجعية.'
                            );
                            continue;
                        }

                        $origQty = $originalTotals[$key]['quantity'];
                        $prevQty = $returnedTotals[$key]['quantity'] ?? 0.00;
                        $currentQty = (float) ($item['quantity'] ?? 0.00);

                        $availableQty = $origQty - $prevQty;
                        if ($currentQty > $availableQty) {
                            $validator->errors()->add(
                                "items.{$index}.quantity",
                                "الكمية المحدثة الحالية ({$currentQty}) تتجاوز الكمية المتبقية القابلة للإرجاع في الفاتورة الأصلية ({$availableQty})."
                            );
                        }
                    }
                }
            }

            // التحقق من بيانات التشغيلات وتواريخ الصلاحية عند تفعيل نظام الباتش
            if (Setting::get('inventory_enable_batches', false)) {
                $this->validateBatchRules($validator, $items, $invoiceType, $parentId, $currentSale);
            }

            // فرض أكبر وحدة قياس داخل مخازن الجملة فقط
            $this->validateWholesaleStoreUnits($validator, $items);
        });
    }

    /**
     * التحقق من التزام سطور الفاتورة بوحدة الجملة فقط في المخازن المحددة كـ wholesale_only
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
     * التحقق من سلامة جدول الأقساط وتطابق مجموعه مع المبلغ المتبقي الآجل للفاتورة عند تفعيل النظام
     */
    protected function validateInstallments(Validator $validator): void
    {
        if (!Setting::get('sales_enable_installments', false)) {
            return;
        }

        $installments = $this->input('installments');
        if (empty($installments) || !is_array($installments)) {
            return;
        }

        if ($this->input('invoice_type') !== 'sale') {
            $validator->errors()->add(
                'installments',
                'جدولة الأقساط متاحة لفواتير المبيعات فقط.'
            );
            return;
        }

        $grandTotalInput = $this->input('grand_total');
        if (!is_numeric($grandTotalInput)) {
            return;
        }

        $grandTotal = round((float) $grandTotalInput, 2);

        if ($this->usesSplitPaymentAmounts()) {
            $cashAmount = is_numeric($this->input('cash_amount')) ? round((float) $this->input('cash_amount'), 2) : 0.0;
            $bankAmount = is_numeric($this->input('bank_amount')) ? round((float) $this->input('bank_amount'), 2) : 0.0;
            $creditAmount = round(max(0.0, $grandTotal - $cashAmount - $bankAmount), 2);
        } else {
            $creditAmount = $this->input('payment_type') === 'credit' ? $grandTotal : 0.0;
        }

        if ($creditAmount <= 0) {
            $validator->errors()->add(
                'installments',
                'لا يوجد مبلغ متبقٍ آجل على الفاتورة لتقسيمه إلى أقساط.'
            );
            return;
        }

        $installmentsSum = 0.0;
        foreach ($installments as $row) {
            if (is_array($row) && is_numeric($row['amount'] ?? null)) {
                $installmentsSum += (float) $row['amount'];
            }
        }

        $roundedSum = round($installmentsSum, 2);
        if (abs($roundedSum - $creditAmount) > 0.01) {
            $validator->errors()->add(
                'installments',
                "مجموع مبالغ الأقساط ({$roundedSum}) يجب أن يساوي المبلغ المتبقي الآجل للفاتورة ({$creditAmount})."
            );
        }
    }

    /**
     * التحقق من سلامة التشغيلات المحددة يدوياً أثناء تعديل المبيعات أو المرتجعات
     */
    protected function validateBatchRules(
        Validator $validator,
        array $items,
        ?string $invoiceType,
        mixed $parentId,
        ?Sale $currentSale
    ): void {
        $storeId = (int) $this->input('store_id');
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $referenceDate = Carbon::today()->toDateString();

        $itemIds = collect($items)->pluck('item_id')->filter()->unique()->all();
        $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');

        $unitIds = collect($items)->pluck('item_unit_id')->filter()->unique()->all();
        $unitsMap = ItemUnit::whereIn('id', $unitIds)->get()->keyBy('id');

        $batchIds = collect($items)->pluck('item_batch_id')->filter()->unique()->all();
        $batchesMap = !empty($batchIds)
            ? ItemBatch::whereIn('id', $batchIds)->get()->keyBy('id')
            : collect();

        if ($invoiceType === 'sale') {
            // الباتشات المستخدمة مسبقاً في نفس الفاتورة يُسمح بالاحتفاظ بها عند التعديل حتى لو انتهت صلاحيتها لاحقاً
            $previouslyUsedBatchIds = $currentSale
                ? $currentSale->items()->with('batchAllocations')->get()
                    ->flatMap(fn ($si) => $si->batchAllocations->pluck('item_batch_id'))
                    ->unique()
                    ->all()
                : [];

            foreach ($items as $index => $row) {
                $itemId = (int) ($row['item_id'] ?? 0);
                /** @var Item|null $itemModel */
                $itemModel = $itemsMap->get($itemId);
                $batchId = !empty($row['item_batch_id']) ? (int) $row['item_batch_id'] : null;

                if (!$itemModel || $batchId === null) {
                    continue;
                }

                if (!$itemModel->usesBatchTracking()) {
                    $validator->errors()->add(
                        "items.{$index}.item_batch_id",
                        "الصنف [{$itemModel->name}] لا يخضع لنظام التشغيلات."
                    );
                    continue;
                }

                /** @var ItemBatch|null $batch */
                $batch = $batchesMap->get($batchId);
                if (!$batch || $batch->item_id !== $itemId || ($storeId > 0 && $batch->store_id !== $storeId)) {
                    $validator->errors()->add(
                        "items.{$index}.item_batch_id",
                        'التشغيلة المحددة لا تنتمي لهذا الصنف أو المستودع.'
                    );
                    continue;
                }

                if (!$batch->is_active) {
                    $validator->errors()->add(
                        "items.{$index}.item_batch_id",
                        "التشغيلة [{$batch->batch_number}] موقوفة وغير متاحة للبيع."
                    );
                    continue;
                }

                $wasAlreadyInSale = in_array($batchId, $previouslyUsedBatchIds, true);
                if (!$wasAlreadyInSale && $blockExpired && $batch->isExpired($referenceDate)) {
                    $validator->errors()->add(
                        "items.{$index}.item_batch_id",
                        "لا يمكن بيع التشغيلة [{$batch->batch_number}] لانتهاء صلاحيتها بتاريخ ({$batch->expiry_date->format('Y-m-d')})."
                    );
                }
            }

            return;
        }

        if ($invoiceType === 'return' && $parentId) {
            $parentSale = Sale::with(['items.batchAllocations'])->find($parentId);
            if (!$parentSale) {
                return;
            }

            $previousReturnsQuery = Sale::where('parent_id', $parentId)
                ->where('invoice_type', 'return')
                ->with(['items.batchAllocations']);

            if ($currentSale) {
                $previousReturnsQuery->where('id', '!=', $currentSale->id);
            }

            $previousReturns = $previousReturnsQuery->get();

            $soldBatchBase = [];
            $itemHasParentAllocations = [];
            foreach ($parentSale->items as $pItem) {
                foreach ($pItem->batchAllocations as $alloc) {
                    $itemHasParentAllocations[$pItem->item_id] = true;
                    $bKey = "{$pItem->item_id}-{$alloc->item_batch_id}";
                    $soldBatchBase[$bKey] = ($soldBatchBase[$bKey] ?? 0.0) + (float) $alloc->base_quantity;
                }
            }

            $returnedBatchBase = [];
            foreach ($previousReturns as $prevReturn) {
                foreach ($prevReturn->items as $rItem) {
                    foreach ($rItem->batchAllocations as $alloc) {
                        $bKey = "{$rItem->item_id}-{$alloc->item_batch_id}";
                        $returnedBatchBase[$bKey] = ($returnedBatchBase[$bKey] ?? 0.0) + (float) $alloc->base_quantity;
                    }
                }
            }

            $requestedBatchBase = [];
            $storeMismatchReported = false;

            foreach ($items as $index => $row) {
                $itemId = (int) ($row['item_id'] ?? 0);
                $itemUnitId = (int) ($row['item_unit_id'] ?? 0);
                /** @var Item|null $itemModel */
                $itemModel = $itemsMap->get($itemId);
                $unitModel = $unitsMap->get($itemUnitId);

                if (!$itemModel || !$itemModel->usesBatchTracking()) {
                    continue;
                }

                $batchId = !empty($row['item_batch_id']) ? (int) $row['item_batch_id'] : null;
                $hasAllocations = !empty($itemHasParentAllocations[$itemId]);

                // إلزام تطابق مستودع المرتجع مع مستودع الفاتورة الأصلية عند وجود تخصيصات تشغيلات
                if ($hasAllocations && $storeId > 0 && (int) $parentSale->store_id !== $storeId) {
                    if (!$storeMismatchReported) {
                        $validator->errors()->add(
                            'store_id',
                            'لا يمكن إرجاع أصناف خاضعة للتشغيلات إلى مستودع مختلف عن مستودع الفاتورة الأصلية.'
                        );
                        $storeMismatchReported = true;
                    }
                    continue;
                }

                if (!$hasAllocations && $batchId === null) {
                    $rawBatch = trim((string) ($row['batch_number'] ?? ''));
                    $rawExpiry = $row['expiry_date'] ?? null;
                    if ($rawBatch === '' || empty($rawExpiry)) {
                        $validator->errors()->add(
                            "items.{$index}.item_batch_id",
                            "يجب تحديد التشغيلة (أو رقم التشغيلة وتاريخ الصلاحية) لإرجاع الصنف [{$itemModel->name}] إلى المخزن."
                        );
                    }
                    continue;
                }

                if ($batchId === null) {
                    continue;
                }

                /** @var ItemBatch|null $batch */
                $batch = $batchesMap->get($batchId);
                if (!$batch || $batch->item_id !== $itemId || ($storeId > 0 && $batch->store_id !== $storeId)) {
                    $validator->errors()->add(
                        "items.{$index}.item_batch_id",
                        'التشغيلة المحددة للمرتجع لا تنتمي لهذا الصنف أو المستودع.'
                    );
                    continue;
                }

                if ($hasAllocations) {
                    $bKey = "{$itemId}-{$batchId}";
                    $origSold = $soldBatchBase[$bKey] ?? 0.0;
                    $prevRet = $returnedBatchBase[$bKey] ?? 0.0;
                    $availableBatchBase = max(0.0, $origSold - $prevRet);

                    $factor = (float) ($unitModel?->conversion_factor ?? 1.0);
                    $reqBase = (float) ($row['quantity'] ?? 0) * $factor;
                    $requestedBatchBase[$bKey] = ($requestedBatchBase[$bKey] ?? 0.0) + $reqBase;

                    if (($requestedBatchBase[$bKey] - $availableBatchBase) > 0.0001) {
                        $validator->errors()->add(
                            "items.{$index}.quantity",
                            "الكمية المرتجعة للتشغيلة [{$batch->batch_number}] تتجاوز الكمية المتبقية القابلة للإرجاع من هذه التشغيلة في الفاتورة الأصلية."
                        );
                    }
                }
            }
        }
    }

    /**
     * التحقق من صلاحية منح أو تعديل الخصم على الفاتورة ومنع الخصم على مستوى السطور.
     */
    protected function validateDiscountPermission($validator): void
    {
        $user = $this->user();
        $canDiscount = $user && $user->can('sale.discount');
        $currentSale = $this->route('sale');

        $incomingDiscount = is_numeric($this->input('discount_amount'))
            ? round((float) $this->input('discount_amount'), 2)
            : 0.0;

        $existingDiscount = $currentSale
            ? round((float) ($currentSale->discount_amount ?? 0), 2)
            : 0.0;

        if (!$canDiscount && $incomingDiscount !== $existingDiscount) {
            $validator->errors()->add(
                'discount_amount',
                'عفواً، لا تملك صلاحية منح أو تعديل الخصم في فواتير المبيعات.'
            );
        }

        $items = $this->input('items', []);
        if (is_array($items)) {
            foreach ($items as $index => $item) {
                $lineDiscount = $item['discount_amount'] ?? 0;
                if (is_numeric($lineDiscount) && (float) $lineDiscount > 0) {
                    $validator->errors()->add(
                        "items.{$index}.discount_amount",
                        'عفواً، الخصم مسموح على إجمالي الفاتورة فقط وليس على مستوى الصنف.'
                    );
                }
            }
        }
    }

    /**
     * يحدد ما إذا كان الطلب يرسل مبالغ منفصلة لفاتورة بيع.
     */
    protected function usesSplitPaymentAmounts(): bool
    {
        return $this->input('invoice_type') === 'sale'
            && ($this->has('cash_amount') || $this->has('bank_amount'));
    }

    /**
     * يحدد ما إذا كانت قيمة مبلغ الدفع الممرر أكبر من صفر.
     */
    protected function paymentAmountIsPositive(string $field): bool
    {
        $amount = $this->input($field);

        return is_numeric($amount) && (float) $amount > 0;
    }

    /**
     * يمنع أن يتجاوز مجموع النقد والبنك إجمالي فاتورة البيع.
     */
    protected function validatePaymentSplit($validator): void
    {
        if (!$this->usesSplitPaymentAmounts()) {
            return;
        }

        $cashInput = $this->input('cash_amount');
        $bankInput = $this->input('bank_amount');
        $grandTotalInput = $this->input('grand_total');

        if (($cashInput !== null && !is_numeric($cashInput))
            || ($bankInput !== null && !is_numeric($bankInput))
            || !is_numeric($grandTotalInput)) {
            return;
        }

        $cashAmount = $cashInput === null ? 0.0 : (float) $cashInput;
        $bankAmount = $bankInput === null ? 0.0 : (float) $bankInput;
        $grandTotal = (float) $grandTotalInput;

        if (round($cashAmount + $bankAmount - $grandTotal, 2) > 0) {
            $validator->errors()->add(
                'bank_amount',
                'مجموع المبلغ النقدي والبنكي لا يجوز أن يتجاوز إجمالي الفاتورة.'
            );
        }
    }

    /**
     * تخصيص أسماء الحقول لرسائل الخطأ العربية الواضحة
     */
    public function attributes(): array
    {
        return [
            'invoice_type'            => 'نوع الفاتورة',
            'parent_id'               => 'فاتورة المبيعات الأصلية',
            'store_id'                => 'المخزن',
            'treasury_id'             => 'الخزنة المالية المستلمة',
            'bank_id'                 => 'الحساب البنكي المستلم',
            'cash_amount'             => 'المبلغ النقدي المدفوع',
            'bank_amount'             => 'المبلغ البنكي المدفوع',
            'customer_id'                  => 'حساب العميل',
            'sales_representative_id'      => 'مندوب المبيعات',
            'collection_representative_id' => 'مندوب التحصيل',
            'invoice_date'            => 'تاريخ الفاتورة',
            'payment_type'            => 'طريقة الدفع',
            'discount_amount'         => 'الخصم الممنوح',
            'grand_total'             => 'الصافي النهائي للمبيعات',
            'installments'            => 'جدول الأقساط',
            'installments.*.due_date' => 'تاريخ استحقاق القسط',
            'installments.*.amount'   => 'مبلغ القسط',
            'installments.*.label'    => 'مسمى الدفعة',
            'installments.*.notes'    => 'ملاحظات القسط',
            'items'                   => 'عناصر الفاتورة',
            'items.*.item_id'         => 'الصنف المباع',
            'items.*.item_unit_id'    => 'وحدة الصنف',
            'items.*.item_batch_id'   => 'تشغيلة الصنف (Batch)',
            'items.*.batch_number'    => 'رقم التشغيلة',
            'items.*.expiry_date'     => 'تاريخ الصلاحية',
            'items.*.quantity'        => 'الكمية المباعة',
            'items.*.unit_price'      => 'سعر البيع للوحدة',
            'items.*.price_type'      => 'نوع السعر المختار',
            'items.*.grand_total'     => 'إجمالي السطر',
            'sale_type'               => 'نوع حركة البيع (داخلي / خارجي)',
            'customer_name_text'      => 'اسم العميل الخارجي (النصي)',
        ];
    }
}