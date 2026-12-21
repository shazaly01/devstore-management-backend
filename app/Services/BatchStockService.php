<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemMovement;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class BatchStockService
{
    /**
     * هامش المقارنة العشرية لتفادي أخطاء الكسور العائمة عند تعدد الوحدات
     */
    private const EPSILON = 0.0001;

    /**
     * البحث عن تشغيلة مطابقة (الصنف + المخزن + رقم الباتش + تاريخ الصلاحية) أو إنشاؤها مع القفل التزامني
     */
    public function findOrCreateBatch(
        int $itemId,
        int $storeId,
        string $batchNumber,
        string $expiryDate,
        float $unitCost = 0.0,
        ?int $supplierId = null
    ): ItemBatch {
        $normalizedBatch = ItemBatch::normalizeBatchNumber($batchNumber);
        $expiryStr = Carbon::parse($expiryDate)->toDateString();

        $existing = ItemBatch::withTrashed()
            ->where('item_id', $itemId)
            ->where('store_id', $storeId)
            ->where('batch_number', $normalizedBatch)
            ->whereDate('expiry_date', $expiryStr)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            $existing->is_active = true;

            if ($unitCost > 0) {
                $existing->unit_cost = $unitCost;
            }

            if ($supplierId !== null && !$existing->supplier_id) {
                $existing->supplier_id = $supplierId;
            }

            if ($existing->isDirty()) {
                $existing->save();
            }

            return $existing;
        }

        try {
            return ItemBatch::create([
                'item_id'          => $itemId,
                'store_id'         => $storeId,
                'supplier_id'      => $supplierId,
                'batch_number'     => $normalizedBatch,
                'expiry_date'      => $expiryStr,
                'current_quantity' => 0.0000,
                'unit_cost'        => $unitCost,
                'is_active'        => true,
            ]);
        } catch (QueryException $e) {
            // في حال حدوث إدراج متزامن في نفس اللحظة على مفتاح التفرد، نعيد الجلب مع القفل
            $concurrent = ItemBatch::withTrashed()
                ->where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->where('batch_number', $normalizedBatch)
                ->whereDate('expiry_date', $expiryStr)
                ->lockForUpdate()
                ->first();

            if ($concurrent) {
                if ($concurrent->trashed()) {
                    $concurrent->restore();
                }

                return $concurrent;
            }

            throw $e;
        }
    }

    /**
     * تحديد أو إنشاء التشغيلة لحركات الإدخال (مشتريات، رصيد افتتاحي، فائض جردي)
     */
    public function resolveBatchForInbound(
        int $itemId,
        int $storeId,
        ?int $itemBatchId = null,
        ?string $batchNumber = null,
        ?string $expiryDate = null,
        float $unitCost = 0.0,
        ?int $supplierId = null
    ): ItemBatch {
        if ($itemBatchId !== null) {
            /** @var ItemBatch $batch */
            $batch = ItemBatch::withTrashed()
                ->where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->findOrFail($itemBatchId);

            if ($batch->trashed()) {
                $batch->restore();
            }

            if ($unitCost > 0) {
                $batch->unit_cost = $unitCost;
                $batch->save();
            }

            return $batch;
        }

        if (empty($batchNumber) || empty($expiryDate)) {
            throw ValidationException::withMessages([
                'items' => ['رقم التشغيلة وتاريخ الصلاحية مطلوبان للصنف الخاضع لتتبع التشغيلات.'],
            ]);
        }

        return $this->findOrCreateBatch(
            $itemId,
            $storeId,
            $batchNumber,
            $expiryDate,
            $unitCost,
            $supplierId
        );
    }

    /**
     * تحديد التشغيلة لحركات الإخراج المباشر (مرتجع مشتريات أو تسوية جردية على باتش قائم)
     */
    public function resolveExistingBatch(
        int $itemId,
        int $storeId,
        ?int $itemBatchId = null,
        ?string $batchNumber = null,
        ?string $expiryDate = null
    ): ItemBatch {
        if ($itemBatchId !== null) {
            /** @var ItemBatch|null $batch */
            $batch = ItemBatch::where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->find($itemBatchId);

            if (!$batch) {
                throw ValidationException::withMessages([
                    'items' => ['التشغيلة المحددة غير موجودة في هذا المستودع.'],
                ]);
            }

            return $batch;
        }

        if (!empty($batchNumber) && !empty($expiryDate)) {
            $normalizedBatch = ItemBatch::normalizeBatchNumber($batchNumber);
            $expiryStr = Carbon::parse($expiryDate)->toDateString();

            $batch = ItemBatch::where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->where('batch_number', $normalizedBatch)
                ->whereDate('expiry_date', $expiryStr)
                ->lockForUpdate()
                ->first();

            if ($batch) {
                return $batch;
            }
        }

        throw ValidationException::withMessages([
            'items' => ['لم يتم العثور على التشغيلة المحددة لهذا الصنف في المستودع.'],
        ]);
    }

    /**
     * تخصيص كميات الصرف للمبيعات تلقائياً وفق سياسة FEFO (الأقرب انتهاءً يخرج أولاً) أو من باتش محدد يدوياً
     *
     * @param  array<int, float>  $reusableBatchCaps  كميات أساسية مُرجعة من نفس الفاتورة قيد التعديل يُسمح بإعادة استهلاكها
     * @return array<int, array{batch: ItemBatch, base_quantity: float}>
     */
    public function allocateForSale(
        int $itemId,
        int $storeId,
        float $requiredBaseQty,
        ?int $preferredBatchId = null,
        ?string $referenceDate = null,
        array $reusableBatchCaps = []
    ): array {
        $refDate = $referenceDate
            ? Carbon::parse($referenceDate)->toDateString()
            : Carbon::today()->toDateString();

        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $itemModel = Item::with(['baseUnit', 'units.unit'])->find($itemId);
        $itemName = $itemModel?->name ?? "صنف رقم {$itemId}";
        $storeModel = Store::find($storeId);
        $unitPolicy = app(StoreUnitPolicyService::class);

        // 1. حالة الاختيار اليدوي لتشغيلة محددة
        if ($preferredBatchId !== null) {
            /** @var ItemBatch|null $batch */
            $batch = ItemBatch::where('id', $preferredBatchId)
                ->where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if (!$batch) {
                throw ValidationException::withMessages([
                    'items' => ["التشغيلة المحددة للصنف [{$itemName}] غير موجودة في المستودع."],
                ]);
            }

            if (!$batch->is_active) {
                throw ValidationException::withMessages([
                    'items' => ["التشغيلة [{$batch->batch_number}] للصنف [{$itemName}] موقوفة وغير متاحة للبيع."],
                ]);
            }

            $reusableCap = (float) ($reusableBatchCaps[$batch->id] ?? 0.0);
            if ($blockExpired && $batch->isExpired($refDate) && ($requiredBaseQty - $reusableCap) > self::EPSILON) {
                throw ValidationException::withMessages([
                    'items' => [
                        "لا يمكن بيع التشغيلة [{$batch->batch_number}] للصنف [{$itemName}] لانتهاء صلاحيتها بتاريخ ({$batch->expiry_date->format('Y-m-d')})."
                    ],
                ]);
            }

            $availableQty = (float) $batch->current_quantity;
            if (($availableQty + self::EPSILON) < $requiredBaseQty) {
                $availLabel = ($storeModel && $storeModel->wholesale_only && $itemModel)
                    ? $unitPolicy->formatErrorStockLabel($storeModel, $itemModel, $availableQty)
                    : "{$availableQty} بالوحدة الأساسية";
                $reqLabel = ($storeModel && $storeModel->wholesale_only && $itemModel)
                    ? $unitPolicy->formatErrorStockLabel($storeModel, $itemModel, $requiredBaseQty)
                    : "{$requiredBaseQty}";

                throw ValidationException::withMessages([
                    'items' => [
                        "الرصيد المتوفر في التشغيلة [{$batch->batch_number}] للصنف [{$itemName}] هو ({$availLabel})، والكمية المطلوبة ({$reqLabel})."
                    ],
                ]);
            }

            return [
                [
                    'batch'         => $batch,
                    'base_quantity' => round($requiredBaseQty, 4),
                ],
            ];
        }

        // 2. حالة الصرف التلقائي حسب الأقرب انتهاءً للصلاحية (FEFO)
        /** @var Collection<int, ItemBatch> $batches */
        $batches = ItemBatch::where('item_id', $itemId)
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->where('current_quantity', '>', self::EPSILON)
            ->fefoOrder()
            ->lockForUpdate()
            ->get();

        $remaining = round($requiredBaseQty, 4);
        $allocations = [];

        foreach ($batches as $batch) {
            if ($remaining <= self::EPSILON) {
                break;
            }

            $currentQty = (float) $batch->current_quantity;
            $reusableCap = (float) ($reusableBatchCaps[$batch->id] ?? 0.0);
            $isExpired = $batch->isExpired($refDate);

            // إذا انتهت صلاحية التشغيلة بعد إنشاء الفاتورة قيد التعديل، نسمح فقط بإعادة استهلاك الكمية السابقة من نفس الفاتورة
            if ($blockExpired && $isExpired) {
                $usableQty = min($currentQty, $reusableCap);
            } else {
                $usableQty = $currentQty;
            }

            if ($usableQty <= self::EPSILON) {
                continue;
            }

            $take = min($remaining, $usableQty);
            $allocations[] = [
                'batch'         => $batch,
                'base_quantity' => round($take, 4),
            ];

            $remaining = round($remaining - $take, 4);
        }

        if ($remaining > self::EPSILON) {
            $totalUsable = round($requiredBaseQty - $remaining, 4);
            $availLabel = ($storeModel && $storeModel->wholesale_only && $itemModel)
                ? $unitPolicy->formatErrorStockLabel($storeModel, $itemModel, $totalUsable)
                : "{$totalUsable} بالوحدة الأساسية";
            $reqLabel = ($storeModel && $storeModel->wholesale_only && $itemModel)
                ? $unitPolicy->formatErrorStockLabel($storeModel, $itemModel, $requiredBaseQty)
                : "{$requiredBaseQty}";

            throw ValidationException::withMessages([
                'items' => [
                    "عفواً، الرصيد الصالح المتوفر في التشغيلات للصنف [{$itemName}] هو ({$availLabel}) فقط، والكمية المطلوبة ({$reqLabel})."
                ],
            ]);
        }

        return $allocations;
    }

    /**
     * تخصيص كميات التحويل بين المخازن:
     * - عند اختيار تشغيلة يدوياً: يُسمح بنقلها حتى لو كانت منتهية الصلاحية أو موقوفة (مثل التحويل لمخزن المرتجعات أو الإتلاف).
     * - عند التخصيص التلقائي: تُختار التشغيلات النشطة الصالحة فقط بترتيب FEFO (الأقرب انتهاءً أولاً).
     *
     * @return array<int, array{batch: ItemBatch, base_quantity: float}>
     */
    public function allocateForTransfer(
        int $itemId,
        int $fromStoreId,
        float $requiredBaseQty,
        ?int $preferredBatchId = null,
        ?string $referenceDate = null
    ): array {
        $refDate = $referenceDate
            ? Carbon::parse($referenceDate)->toDateString()
            : Carbon::today()->toDateString();

        $itemModel = Item::with(['baseUnit', 'units.unit'])->find($itemId);
        $itemName = $itemModel?->name ?? "صنف رقم {$itemId}";
        $fromStoreModel = Store::find($fromStoreId);
        $unitPolicy = app(StoreUnitPolicyService::class);

        // 1. حالة الاختيار اليدوي لتشغيلة محددة (يشمل التشغيلات المنتهية أو الموقوفة لإتاحة نقلها لمخزن التوالف/المرتجعات)
        if ($preferredBatchId !== null) {
            /** @var ItemBatch|null $batch */
            $batch = ItemBatch::where('id', $preferredBatchId)
                ->where('item_id', $itemId)
                ->where('store_id', $fromStoreId)
                ->lockForUpdate()
                ->first();

            if (!$batch) {
                throw ValidationException::withMessages([
                    'items' => ["التشغيلة المحددة للصنف [{$itemName}] غير موجودة في المخزن المُرسل."],
                ]);
            }

            $availableQty = (float) $batch->current_quantity;
            if (($availableQty + self::EPSILON) < $requiredBaseQty) {
                $availLabel = ($fromStoreModel && $fromStoreModel->wholesale_only && $itemModel)
                    ? $unitPolicy->formatErrorStockLabel($fromStoreModel, $itemModel, $availableQty)
                    : "{$availableQty} بالوحدة الأساسية";
                $reqLabel = ($fromStoreModel && $fromStoreModel->wholesale_only && $itemModel)
                    ? $unitPolicy->formatErrorStockLabel($fromStoreModel, $itemModel, $requiredBaseQty)
                    : "{$requiredBaseQty}";

                throw ValidationException::withMessages([
                    'items' => [
                        "الرصيد المتوفر في التشغيلة [{$batch->batch_number}] للصنف [{$itemName}] هو ({$availLabel})، والكمية المطلوبة للتحويل ({$reqLabel})."
                    ],
                ]);
            }

            return [
                [
                    'batch'         => $batch,
                    'base_quantity' => round($requiredBaseQty, 4),
                ],
            ];
        }

        // 2. حالة التخصيص التلقائي FEFO من التشغيلات النشطة غير المنتهية الصلاحية فقط
        /** @var Collection<int, ItemBatch> $batches */
        $batches = ItemBatch::where('item_id', $itemId)
            ->where('store_id', $fromStoreId)
            ->where('is_active', true)
            ->where('current_quantity', '>', self::EPSILON)
            ->whereDate('expiry_date', '>=', $refDate)
            ->fefoOrder()
            ->lockForUpdate()
            ->get();

        $remaining = round($requiredBaseQty, 4);
        $allocations = [];

        foreach ($batches as $batch) {
            if ($remaining <= self::EPSILON) {
                break;
            }

            $usableQty = (float) $batch->current_quantity;
            if ($usableQty <= self::EPSILON) {
                continue;
            }

            $take = min($remaining, $usableQty);
            $allocations[] = [
                'batch'         => $batch,
                'base_quantity' => round($take, 4),
            ];

            $remaining = round($remaining - $take, 4);
        }

        if ($remaining > self::EPSILON) {
            $totalUsable = round($requiredBaseQty - $remaining, 4);
            $availLabel = ($fromStoreModel && $fromStoreModel->wholesale_only && $itemModel)
                ? $unitPolicy->formatErrorStockLabel($fromStoreModel, $itemModel, $totalUsable)
                : "{$totalUsable} بالوحدة الأساسية";
            $reqLabel = ($fromStoreModel && $fromStoreModel->wholesale_only && $itemModel)
                ? $unitPolicy->formatErrorStockLabel($fromStoreModel, $itemModel, $requiredBaseQty)
                : "{$requiredBaseQty}";

            throw ValidationException::withMessages([
                'items' => [
                    "عفواً، الرصيد الصالح المتوفر في التشغيلات النشطة للصنف [{$itemName}] بالمخزن المُرسل هو ({$availLabel}) فقط، والكمية المطلوبة للتحويل ({$reqLabel}). لنقل تشغيلة منتهية أو موقوفة يرجى اختيارها يدوياً."
                ],
            ]);
        }

        return $allocations;
    }

    /**
     * تحديد توزيعات مرتجع المبيعات على التشغيلات (يدوياً أو تلقائياً عكس ترتيب FEFO من الفاتورة الأصلية)
     *
     * @param  array<int, float>  $alreadyReturnedByBatch  كميات أساسية مُرجعة مسبقاً لكل item_batch_id
     * @return array<int, array{batch: ItemBatch, base_quantity: float}>
     */
    public function allocateForSaleReturn(
        int $itemId,
        int $storeId,
        float $returnBaseQty,
        ?Sale $parentSale = null,
        ?int $preferredBatchId = null,
        ?string $batchNumber = null,
        ?string $expiryDate = null,
        array $alreadyReturnedByBatch = []
    ): array {
        $itemName = Item::where('id', $itemId)->value('name') ?? "صنف رقم {$itemId}";

        // تجميع التشغيلات المصروفة فعلياً لهذا الصنف في الفاتورة الأصلية (إن وجدت)
        $soldByBatch = [];
        if ($parentSale) {
            $parentSale->loadMissing('items.batchAllocations');

            foreach ($parentSale->items as $pItem) {
                if ((int) $pItem->item_id !== $itemId) {
                    continue;
                }

                foreach ($pItem->batchAllocations as $alloc) {
                    $bId = (int) $alloc->item_batch_id;
                    if (!isset($soldByBatch[$bId])) {
                        $soldByBatch[$bId] = [
                            'item_batch_id' => $bId,
                            'expiry_date'   => $alloc->expiry_date ? Carbon::parse($alloc->expiry_date)->format('Y-m-d') : '9999-12-31',
                            'sold_base'     => 0.0,
                        ];
                    }
                    $soldByBatch[$bId]['sold_base'] = round($soldByBatch[$bId]['sold_base'] + (float) $alloc->base_quantity, 4);
                }
            }
        }

        // حماية التطابق المخزني: إذا كانت الفاتورة الأصلية صرفت من تشغيلات، يجب أن يعود المرتجع إلى نفس المستودع
        if ($parentSale && !empty($soldByBatch) && (int) $parentSale->store_id !== $storeId) {
            throw ValidationException::withMessages([
                'store_id' => [
                    "لا يمكن إرجاع تشغيلات الصنف [{$itemName}] إلى مستودع مختلف عن مستودع الفاتورة الأصلية."
                ],
            ]);
        }

        // 1. إذا حدد المستخدم تشغيلة بعينها للمرتجع
        if ($preferredBatchId !== null) {
            /** @var ItemBatch|null $batch */
            $batch = ItemBatch::withTrashed()
                ->where('id', $preferredBatchId)
                ->where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if (!$batch) {
                throw ValidationException::withMessages([
                    'items' => ["التشغيلة المحددة لمرتجع الصنف [{$itemName}] غير موجودة في المستودع."],
                ]);
            }

            // التحقق من أن التشغيلة صُرفت فعلاً في الفاتورة الأصلية ولم تتجاوز المتبقي القابل للإرجاع
            if (!empty($soldByBatch)) {
                if (!isset($soldByBatch[$preferredBatchId])) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "التشغيلة [{$batch->batch_number}] للصنف [{$itemName}] لم تُصرف ضمن الفاتورة الأصلية ولا يمكن الإرجاع إليها."
                        ],
                    ]);
                }

                $alreadyReturned = (float) ($alreadyReturnedByBatch[$preferredBatchId] ?? 0.0);
                $returnable = round(max(0.0, $soldByBatch[$preferredBatchId]['sold_base'] - $alreadyReturned), 4);

                if (($returnBaseQty - $returnable) > self::EPSILON) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "الكمية المرتجعة للتشغيلة [{$batch->batch_number}] للصنف [{$itemName}] تتجاوز الكمية المتبقية القابلة للإرجاع ({$returnable}) بالوحدة الأساسية من الفاتورة الأصلية."
                        ],
                    ]);
                }
            }

            if ($batch->trashed()) {
                $batch->restore();
            }

            return [
                [
                    'batch'         => $batch,
                    'base_quantity' => round($returnBaseQty, 4),
                ],
            ];
        }

        // 2. الإرجاع التلقائي على نفس التشغيلات التي صُرفت منها الفاتورة الأصلية (الأبعد صلاحية يُعاد أولاً)
        if (!empty($soldByBatch)) {
            // ترتيب عكسي لـ FEFO: إعادة التشغيلات ذات الصلاحية الأبعد أولاً
            $sortedEntries = array_values($soldByBatch);
            usort($sortedEntries, function (array $a, array $b) {
                $cmp = strcmp($b['expiry_date'], $a['expiry_date']);
                return $cmp !== 0 ? $cmp : ($b['item_batch_id'] <=> $a['item_batch_id']);
            });

            $remaining = round($returnBaseQty, 4);
            $allocations = [];

            foreach ($sortedEntries as $entry) {
                if ($remaining <= self::EPSILON) {
                    break;
                }

                $bId = $entry['item_batch_id'];
                $alreadyReturned = (float) ($alreadyReturnedByBatch[$bId] ?? 0.0);
                $returnable = round(max(0.0, $entry['sold_base'] - $alreadyReturned), 4);

                if ($returnable <= self::EPSILON) {
                    continue;
                }

                /** @var ItemBatch|null $batch */
                $batch = ItemBatch::withTrashed()
                    ->where('id', $bId)
                    ->where('item_id', $itemId)
                    ->where('store_id', $storeId)
                    ->lockForUpdate()
                    ->first();

                if (!$batch) {
                    continue;
                }

                if ($batch->trashed()) {
                    $batch->restore();
                }

                $take = min($remaining, $returnable);
                $allocations[] = [
                    'batch'         => $batch,
                    'base_quantity' => round($take, 4),
                ];

                $remaining = round($remaining - $take, 4);
            }

            if ($remaining > self::EPSILON) {
                throw ValidationException::withMessages([
                    'items' => [
                        "الكمية المرتجعة للصنف [{$itemName}] تتجاوز الكميات المتبقية القابلة للإرجاع في تشغيلات الفاتورة الأصلية."
                    ],
                ]);
            }

            return $allocations;
        }

        // 3. حالة الفواتير القديمة الصادرة قبل تفعيل نظام الباتش مع إدخال رقم التشغيلة وتاريخ الصلاحية
        if (!empty($batchNumber) && !empty($expiryDate)) {
            $batch = $this->findOrCreateBatch($itemId, $storeId, $batchNumber, $expiryDate);

            return [
                [
                    'batch'         => $batch,
                    'base_quantity' => round($returnBaseQty, 4),
                ],
            ];
        }

        throw ValidationException::withMessages([
            'items' => [
                "يجب تحديد التشغيلة (أو رقم التشغيلة وتاريخ الصلاحية) لإتمام مرتجع الصنف [{$itemName}]."
            ],
        ]);
    }

    /**
     * التحقق قبل حذف فاتورة مشتريات مؤكدة أو رصيد افتتاحي من عدم وجود مبيعات سابقة استهلكت تشغيلاتها
     */
    public function assertDocumentBatchesCanReverse(string $documentNo): void
    {
        $movements = ItemMovement::where('document_no', $documentNo)
            ->whereNotNull('item_batch_id')
            ->get();

        if ($movements->isEmpty()) {
            return;
        }

        $netAddedByBatch = [];
        foreach ($movements as $movement) {
            $bId = (int) $movement->item_batch_id;
            $netAddedByBatch[$bId] = ($netAddedByBatch[$bId] ?? 0.0) + (float) $movement->base_quantity;
        }

        foreach ($netAddedByBatch as $batchId => $netAdded) {
            if ($netAdded <= self::EPSILON) {
                continue;
            }

            /** @var ItemBatch|null $batch */
            $batch = ItemBatch::withTrashed()
                ->lockForUpdate()
                ->find($batchId);

            if ($batch && (($batch->current_quantity - $netAdded) < -self::EPSILON)) {
                throw ValidationException::withMessages([
                    'document' => [
                        "لا يمكن حذف أو إلغاء المستند ({$documentNo}) لأنه تم صرف كميات بالفعل من التشغيلة [{$batch->batch_number}] في عمليات بيع أو حركات لاحقة."
                    ],
                ]);
            }
        }
    }

    /**
     * التحقق المؤجل داخل المعاملة الذرية بعد إعادة بناء المستند المحدّث من عدم وجود أي تشغيلة برصيد سالب
     *
     * @param  array<int, int>  $batchIds
     */
    public function assertBatchesNonNegative(array $batchIds): void
    {
        $uniqueIds = array_values(array_unique(array_filter($batchIds)));
        if (empty($uniqueIds)) {
            return;
        }

        $batches = ItemBatch::withTrashed()
            ->whereIn('id', $uniqueIds)
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ((float) $batch->current_quantity < -self::EPSILON) {
                throw ValidationException::withMessages([
                    'items' => [
                        "لا يمكن حفظ التعديل لأن رصيد التشغيلة [{$batch->batch_number}] سيصبح سالباً ({$batch->current_quantity}) نتيجة مبيعات أو حركات سابقة مرتبطة بها."
                    ],
                ]);
            }
        }
    }

    /**
     * مزامنة حقل expiry_date في بطاقة الصنف ليحمل دائماً أقرب تاريخ صلاحية لتشغيلة نشطة ذات رصيد متاح
     */
    public function syncItemNearestExpiry(int $itemId): void
    {
        $nearestActiveExpiry = ItemBatch::where('item_id', $itemId)
            ->where('is_active', true)
            ->where('current_quantity', '>', self::EPSILON)
            ->orderBy('expiry_date', 'asc')
            ->value('expiry_date');

        if ($nearestActiveExpiry === null) {
            $nearestActiveExpiry = ItemBatch::where('item_id', $itemId)
                ->orderBy('expiry_date', 'desc')
                ->value('expiry_date');
        }

        $formatted = $nearestActiveExpiry
            ? Carbon::parse($nearestActiveExpiry)->toDateString()
            : null;

        Item::where('id', $itemId)->update([
            'expiry_date' => $formatted,
        ]);
    }
}