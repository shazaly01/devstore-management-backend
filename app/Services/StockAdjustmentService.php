<?php

namespace App\Services;

use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\JournalEntry;
use App\Models\Account;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\ItemStock;
use App\Models\Store;
use App\Services\StockMovementService;
use App\Services\JournalEntryService;
use App\Services\BatchStockService;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Exception;

class StockAdjustmentService
{
    protected StockMovementService $stockMovementService;
    protected JournalEntryService $journalEntryService;
    protected BatchStockService $batchService;

    public function __construct(
        StockMovementService $stockMovementService,
        JournalEntryService $journalEntryService,
        BatchStockService $batchService
    ) {
        $this->stockMovementService = $stockMovementService;
        $this->journalEntryService = $journalEntryService;
        $this->batchService = $batchService;
    }

    /**
     * العلاقات القياسية المحملة لمستندات التسويات الجردية
     */
    public function defaultRelations(): array
    {
        return [
            'items.stockAdjustment',
            'items.batch',
            'items.item.stocks',
            'items.item.units.unit',
            'items.itemUnit.unit',
            'store',
            'user',
            'confirmedBy',
            'journalEntry',
        ];
    }

    /**
     * إنشاء مستند تسوية جردية جديد (مسودة بدون أثر أو مؤكد مع توليد القيود والحركات فوراً)
     */
    public function createAdjustment(array $data, int $userId): StockAdjustment
    {
        $status = ($data['status'] ?? StockAdjustment::STATUS_CONFIRMED) === StockAdjustment::STATUS_DRAFT
            ? StockAdjustment::STATUS_DRAFT
            : StockAdjustment::STATUS_CONFIRMED;

        return DB::transaction(function () use ($data, $userId, $status) {
            // 1. إنشاء رأس مستند التسوية الجردية
            $adjustment = StockAdjustment::create([
                'store_id'        => $data['store_id'],
                'adjustment_date' => $data['adjustment_date'],
                'status'          => $status,
                'notes'           => $data['notes'] ?? null,
                'user_id'         => $userId,
            ]);

            if ($status === StockAdjustment::STATUS_DRAFT) {
                $this->syncDraftItems($adjustment, $data['items']);

                return $adjustment->load($this->defaultRelations());
            }

            return $this->postItemsToInventoryAndJournal($adjustment, $data['items'], $userId);
        });
    }

    /**
     * تعديل مستند تسوية قائم (المسودة في أي وقت، والمؤكد بنفس اليوم فقط لحماية الفترات المالية)
     */
    public function updateAdjustment(StockAdjustment $adjustment, array $data, int $userId): StockAdjustment
    {
        if (!$adjustment->isDraft() && !Carbon::parse($adjustment->adjustment_date)->isSameDay(Carbon::now())) {
            throw new Exception('لا يمكن تعديل مستندات التسوية الجردية العائدة لأيام سابقة مباشرة لحفظ سلامة الفترات المالية المحاسبية.');
        }

        return DB::transaction(function () use ($adjustment, $data, $userId) {
            if ($adjustment->isDraft()) {
                $adjustment->items()->delete();
                $adjustment->update([
                    'store_id'        => $data['store_id'],
                    'adjustment_date' => $data['adjustment_date'],
                    'notes'           => $data['notes'] ?? null,
                    'user_id'         => $userId,
                ]);

                $this->syncDraftItems($adjustment, $data['items']);

                if (($data['status'] ?? StockAdjustment::STATUS_DRAFT) === StockAdjustment::STATUS_CONFIRMED) {
                    return $this->confirmAdjustment($adjustment, [], $userId);
                }

                return $adjustment->refresh()->load($this->defaultRelations());
            }

            // 1. مسح وإزاحة كافة الحركات المخزنية القديمة وعكس الـ Cache والتشغيلات كمياً
            $affectedBatchIds = $this->stockMovementService->clearDocumentMovements($adjustment->adjustment_number);

            // 2. تدمير وحذف القيد المالي القديم المرتبط بالتسوية
            if ($adjustment->journal_entry_id) {
                $oldEntry = JournalEntry::find($adjustment->journal_entry_id);
                if ($oldEntry) {
                    $this->journalEntryService->deleteEntry($oldEntry);
                    $oldEntry->forceDelete();
                }
            }

            // 3. مسح أسطر تفاصيل الأصناف القديمة داخل مستند التسوية
            $adjustment->items()->delete();

            // 4. تحديث بيانات رأس مستند التسوية الجردية
            $adjustment->update([
                'store_id'        => $data['store_id'],
                'adjustment_date' => $data['adjustment_date'],
                'notes'           => $data['notes'] ?? null,
                'user_id'         => $userId,
            ]);

            return $this->postItemsToInventoryAndJournal(
                $adjustment,
                $data['items'],
                $userId,
                $affectedBatchIds,
                'إعادة بناء حركة تسوية تلقائية ناتجة عن مستند رقم: ' . $adjustment->adjustment_number
            );
        });
    }

    /**
     * حذف مستند تسوية جردية ناعماً (المسودة تُحذف مباشرة دون عكس قيود أو حركات)
     */
    public function deleteAdjustment(StockAdjustment $adjustment): void
    {
        DB::transaction(function () use ($adjustment) {
            if ($adjustment->isDraft()) {
                $adjustment->delete();

                return;
            }

            // منع الحذف إذا كانت التسوية أضافت فائضاً لتشغيلة تم صرف كميات منها لاحقاً
            $this->batchService->assertDocumentBatchesCanReverse($adjustment->adjustment_number);

            // 1. مسح وإزاحة الأثر الكمي تماماً وإعادة المخازن لحالتها السابقة
            $this->stockMovementService->clearDocumentMovements($adjustment->adjustment_number);

            // 2. حذف وإلغاء أسطر القيد المالي المرتبط من الدفاتر الحسابية
            if ($adjustment->journal_entry_id) {
                $oldEntry = JournalEntry::find($adjustment->journal_entry_id);
                if ($oldEntry) {
                    $this->journalEntryService->deleteEntry($oldEntry);
                }
            }

            // 3. عمل الحذف الناعم لرأس مستند التسوية
            $adjustment->delete();
        });
    }

    /**
     * جلب مسودة التسوية الجردية المفتوحة للمخزن أو إنشاء واحدة جديدة لجلسة الجرد السريع
     */
    public function getOrCreateActiveDraft(int $storeId, int $userId): StockAdjustment
    {
        $draft = StockAdjustment::where('store_id', $storeId)
            ->where('status', StockAdjustment::STATUS_DRAFT)
            ->latest('id')
            ->first();

        if (!$draft) {
            $draft = $this->createQuickCountDraft($storeId, $userId);
        }

        return $draft->load($this->defaultRelations());
    }

    /**
     * جلب مسودة التسوية الجارية للمخزن (التي بها أصناف فقط) دون إنشاء أي مستند
     */
    public function findActiveDraft(int $storeId): ?StockAdjustment
    {
        return StockAdjustment::where('store_id', $storeId)
            ->where('status', StockAdjustment::STATUS_DRAFT)
            ->whereHas('items')
            ->with($this->defaultRelations())
            ->latest('id')
            ->first();
    }

    /**
     * حفظ عدّ صنف في المسودة الجارية للمخزن، وفتح المسودة مع أول صنف فقط ضمن نفس العملية
     */
    public function saveItemToActiveDraft(int $storeId, array $data, int $userId): StockAdjustment
    {
        return DB::transaction(function () use ($storeId, $data, $userId) {
            // قفل المخزن يمنع فتح مسودتين إذا بدأ مستخدمان الجرد في نفس اللحظة
            Store::lockForUpdate()->findOrFail($storeId);

            $draft = $this->findActiveDraft($storeId) ?? $this->createQuickCountDraft($storeId, $userId);

            return $this->upsertDraftItem($draft, $data, $userId);
        });
    }

    /**
     * إنشاء رأس مسودة التسوية لجلسة الجرد السريع بتاريخ لحظة بدء العدّ
     */
    private function createQuickCountDraft(int $storeId, int $userId): StockAdjustment
    {
        return StockAdjustment::create([
            'store_id'        => $storeId,
            'adjustment_date' => now(),
            'status'          => StockAdjustment::STATUS_DRAFT,
            'notes'           => 'جلسة جرد سريع - تسوية جردية',
            'user_id'         => $userId,
        ]);
    }

    /**
     * حفظ أو تحديث أو جمع عدّ صنف واحد داخل مسودة التسوية الجردية مع لقطة الرصيد الدفتري
     */
    public function upsertDraftItem(StockAdjustment $draft, array $data, int $userId): StockAdjustment
    {
        return DB::transaction(function () use ($draft, $data, $userId) {
            /** @var StockAdjustment $lockedDraft */
            $lockedDraft = StockAdjustment::lockForUpdate()->findOrFail($draft->id);
            if (!$lockedDraft->isDraft()) {
                throw new Exception('لا يمكن تعديل أصناف مستند تسوية جردية تم اعتماده وترحيله مسبقاً.');
            }

            $item = Item::with([
                'units.unit',
                'baseUnit',
                'stocks' => fn ($q) => $q->where('store_id', $lockedDraft->store_id),
            ])->findOrFail((int) $data['item_id']);

            $this->assertItemIsStockable($item);

            $mode = $data['mode'] ?? 'replace';
            $lines = $data['lines'] ?? [];
            $usesBatch = $item->usesBatchTracking();
            $unitsById = $item->units->keyBy('id');
            $storeModel = Store::find((int) $lockedDraft->store_id);
            $unitPolicy = app(StoreUnitPolicyService::class);
            $baseItemUnit = ($storeModel && $storeModel->wholesale_only)
                ? ($unitPolicy->resolveWholesaleUnit($item) ?? $this->resolveBaseItemUnit($item))
                : $this->resolveBaseItemUnit($item);

            if ($storeModel && $storeModel->wholesale_only) {
                foreach ($lines as $line) {
                    $candidateUnit = $unitsById->get((int) ($line['item_unit_id'] ?? 0));
                    if ($candidateUnit) {
                        $unitPolicy->assertAllowedUnitForStore($storeModel, $item, $candidateUnit);
                    }
                }
            }

            if ($usesBatch) {
                $this->upsertBatchDraftLines($lockedDraft, $item, $lines, $unitsById, $baseItemUnit, $mode);
            } else {
                $this->upsertStandardDraftLines($lockedDraft, $item, $lines, $unitsById, $baseItemUnit, $mode);
            }

            $lockedDraft->update(['user_id' => $userId]);

            return $lockedDraft->refresh()->load($this->defaultRelations());
        });
    }

    /**
     * حذف سطر صنف محدد من مسودة التسوية الجردية (وتُحذف المسودة نفسها ويُعاد null عند حذف آخر سطر)
     */
    public function removeDraftItem(StockAdjustment $draft, int $lineId): ?StockAdjustment
    {
        return DB::transaction(function () use ($draft, $lineId) {
            /** @var StockAdjustment $lockedDraft */
            $lockedDraft = StockAdjustment::lockForUpdate()->findOrFail($draft->id);
            if (!$lockedDraft->isDraft()) {
                throw new Exception('لا يمكن حذف أسطر من مستند تسوية جردية معتمد.');
            }

            $line = $lockedDraft->items()->where('id', $lineId)->firstOrFail();
            $line->delete();

            if ($lockedDraft->items()->doesntExist()) {
                $lockedDraft->delete();

                return null;
            }

            return $lockedDraft->refresh()->load($this->defaultRelations());
        });
    }

    /**
     * توليد ملخص مراجعة المسودة قبل الاعتماد (الأصناف المجرودة + المتحركة أثناء الجرد + غير المجرودة ذات الرصيد)
     */
    public function getDraftReviewSummary(StockAdjustment $draft): array
    {
        $draft->load($this->defaultRelations());

        $totalShortage = 0.0;
        $totalSurplus = 0.0;
        $movedItems = [];
        $countedItemIds = [];
        $countedBatchIds = [];

        foreach ($draft->items as $line) {
            $countedItemIds[] = $line->item_id;
            if ($line->item_batch_id) {
                $countedBatchIds[] = $line->item_batch_id;
            }

            $unitFactor = (float) ($line->itemUnit?->conversion_factor ?? 1.0);
            if ($unitFactor <= 0) {
                $unitFactor = 1.0;
            }
            $storeStock = (float) ($line->item?->stocks->where('store_id', $draft->store_id)->first()?->current_quantity ?? 0);
            $liveBaseQty = $this->resolveLiveBaseQuantity($line, $storeStock);
            $liveBookQty = round($liveBaseQty / $unitFactor, 4);

            $baseDiff = round($this->toBaseQuantity((float) $line->physical_quantity, $unitFactor) - $liveBaseQty, 4);
            $value = abs($baseDiff * (float) $line->unit_cost / $unitFactor);
            if ($baseDiff < 0) {
                $totalShortage += $value;
            } elseif ($baseDiff > 0) {
                $totalSurplus += $value;
            }

            $snapshotQty = $line->snapshot_book_quantity !== null ? (float) $line->snapshot_book_quantity : null;
            if ($snapshotQty !== null && abs($liveBookQty - $snapshotQty) >= 0.0001) {
                $deltaSinceCount = round($liveBookQty - $snapshotQty, 4);
                $movedItems[] = [
                    'line_id'                    => $line->id,
                    'item_id'                    => $line->item_id,
                    'item_name'                  => $line->item?->name,
                    'unit_name'                  => $line->itemUnit?->unit?->name,
                    'batch_number'               => $line->batch_number,
                    'snapshot_book_quantity'     => $snapshotQty,
                    'live_book_quantity'         => $liveBookQty,
                    'delta_since_count'          => $deltaSinceCount,
                    'physical_quantity'          => (float) $line->physical_quantity,
                    'adjusted_physical_quantity' => max(0.0, round((float) $line->physical_quantity + $deltaSinceCount, 4)),
                    'counted_at'                 => $line->counted_at?->format('Y-m-d H:i:s'),
                ];
            }
        }

        $countedItemIds = array_values(array_unique($countedItemIds));
        $countedBatchIds = array_values(array_unique($countedBatchIds));

        $uncountedWithStock = $this->findUncountedWithStock($draft->store_id, $countedItemIds, $countedBatchIds);

        return [
            'summary' => [
                'counted_items_count'        => count($countedItemIds),
                'counted_lines_count'        => $draft->items->count(),
                'total_shortage_value'       => round($totalShortage, 2),
                'total_surplus_value'        => round($totalSurplus, 2),
                'net_difference_value'       => round($totalSurplus - $totalShortage, 2),
                'moved_items_count'          => count($movedItems),
                'uncounted_with_stock_count' => count($uncountedWithStock),
            ],
            'moved_items'          => $movedItems,
            'uncounted_with_stock' => $uncountedWithStock,
        ];
    }

    /**
     * اعتماد وترحيل مسودة التسوية الجردية مع معالجة الأصناف المتحركة وغير المجرودة وتوليد قيد واحد متوازن
     */
    public function confirmAdjustment(StockAdjustment $draft, array $options, int $userId): StockAdjustment
    {
        return DB::transaction(function () use ($draft, $options, $userId) {
            /** @var StockAdjustment $lockedDraft */
            $lockedDraft = StockAdjustment::lockForUpdate()->findOrFail($draft->id);
            if (!$lockedDraft->isDraft()) {
                throw new Exception('تم اعتماد وترحيل مستند التسوية الجردية هذا مسبقاً.');
            }

            $movementResolution = $options['movement_resolution'] ?? 'keep_physical';
            $zeroUncounted = (bool) ($options['zero_uncounted'] ?? false);

            $headerUpdates = [];
            if (!empty($options['adjustment_date'])) {
                $headerUpdates['adjustment_date'] = $options['adjustment_date'];
            }
            if (array_key_exists('notes', $options) && $options['notes'] !== null) {
                $headerUpdates['notes'] = $options['notes'];
            }
            if (!empty($headerUpdates)) {
                $lockedDraft->update($headerUpdates);
            }

            $draftItems = $lockedDraft->items()
                ->with(['item.stocks' => fn ($q) => $q->where('store_id', $lockedDraft->store_id), 'itemUnit', 'batch'])
                ->get();

            $itemsPayload = [];
            $countedItemIds = [];
            $countedBatchIds = [];

            foreach ($draftItems as $line) {
                $countedItemIds[] = $line->item_id;
                if ($line->item_batch_id) {
                    $countedBatchIds[] = $line->item_batch_id;
                }

                $factor = (float) ($line->itemUnit?->conversion_factor ?? 1.0);
                if ($factor <= 0) {
                    $factor = 1.0;
                }
                $physicalQty = (float) $line->physical_quantity;
                $physicalBase = $this->toBaseQuantity($physicalQty, $factor);
                if ($movementResolution === 'adjust_by_delta' && $line->snapshot_book_quantity !== null) {
                    $storeStock = (float) ($line->item?->stocks->first()?->current_quantity ?? 0);
                    $liveBase = $this->resolveLiveBaseQuantity($line, $storeStock);
                    $baseDelta = round($liveBase - $this->toBaseQuantity((float) $line->snapshot_book_quantity, $factor), 4);
                    if (abs($baseDelta) > $this->roundingTolerance($factor)) {
                        $physicalBase = max(0.0, round($physicalBase + $baseDelta, 4));
                        $physicalQty = round($physicalBase / $factor, 4);
                    }
                }

                $itemsPayload[] = [
                    'item_id'                => $line->item_id,
                    'item_unit_id'           => $line->item_unit_id,
                    'item_batch_id'          => $line->item_batch_id,
                    'batch_number'           => $line->batch_number,
                    'expiry_date'            => $line->expiry_date?->format('Y-m-d'),
                    'physical_quantity'      => $physicalQty,
                    'physical_base_quantity' => $physicalBase,
                    'snapshot_book_quantity' => $line->snapshot_book_quantity,
                    'counted_at'             => $line->counted_at,
                    'unit_cost'              => (float) $line->unit_cost,
                ];
            }

            if ($zeroUncounted) {
                $uncounted = $this->findUncountedWithStock(
                    $lockedDraft->store_id,
                    array_values(array_unique($countedItemIds)),
                    array_values(array_unique($countedBatchIds))
                );

                foreach ($uncounted as $row) {
                    $itemsPayload[] = [
                        'item_id'                => $row['item_id'],
                        'item_unit_id'           => $row['base_item_unit_id'],
                        'item_batch_id'          => $row['item_batch_id'],
                        'batch_number'           => $row['batch_number'],
                        'expiry_date'            => $row['expiry_date'],
                        'physical_quantity'      => 0.0,
                        'snapshot_book_quantity' => (float) $row['book_quantity'],
                        'counted_at'             => now(),
                        'unit_cost'              => (float) $row['unit_cost'],
                    ];
                }
            }

            if (empty($itemsPayload)) {
                throw new Exception('لا يمكن اعتماد مسودة تسوية جردية فارغة بدون أصناف.');
            }

            $lockedDraft->items()->delete();

            return $this->postItemsToInventoryAndJournal($lockedDraft, $itemsPayload, $userId);
        });
    }

    /**
     * حفظ سطور مسودة التسوية مع تسجيل لقطة الرصيد الدفتري لحظة الإدخال
     */
    private function syncDraftItems(StockAdjustment $adjustment, array $items): void
    {
        $itemIds = collect($items)->pluck('item_id')->unique()->all();
        $unitIds = collect($items)->pluck('item_unit_id')->unique()->all();

        $itemsMap = Item::with(['stocks' => fn ($q) => $q->where('store_id', $adjustment->store_id)])
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');
        $unitsMap = ItemUnit::whereIn('id', $unitIds)->get()->keyBy('id');

        $batchIds = collect($items)->pluck('item_batch_id')->filter()->unique()->all();
        $batchesMap = !empty($batchIds) ? ItemBatch::whereIn('id', $batchIds)->get()->keyBy('id') : collect();

        foreach ($items as $itemData) {
            /** @var Item|null $item */
            $item = $itemsMap->get((int) $itemData['item_id']);
            if (!$item) {
                throw new Exception('خطأ لوجستي: الصنف المحدد غير موجود في النظام.');
            }
            $this->assertItemIsStockable($item);

            /** @var ItemUnit|null $itemUnit */
            $itemUnit = $unitsMap->get((int) $itemData['item_unit_id']);
            if (!$itemUnit || $itemUnit->item_id !== $item->id) {
                throw new Exception('خطأ لوجستي: وحدة الصنف المحددة غير متطابقة.');
            }

            $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
            $physicalQty = (float) $itemData['physical_quantity'];
            $unitCost = isset($itemData['unit_cost']) ? (float) $itemData['unit_cost'] : (float) $itemUnit->cost;

            $itemBatchId = null;
            $normalizedBatch = null;
            $expiryStr = null;

            if ($item->usesBatchTracking()) {
                if (!empty($itemData['item_batch_id'])) {
                    /** @var ItemBatch|null $batch */
                    $batch = $batchesMap->get((int) $itemData['item_batch_id']);
                    $itemBatchId = $batch?->id;
                    $normalizedBatch = $batch?->batch_number;
                    $expiryStr = $batch?->expiry_date?->format('Y-m-d');
                    $baseBook = $batch ? (float) $batch->current_quantity : 0.0;
                } else {
                    $rawBatch = trim((string) ($itemData['batch_number'] ?? ''));
                    $normalizedBatch = $rawBatch !== '' ? ItemBatch::normalizeBatchNumber($rawBatch) : null;
                    $expiryStr = !empty($itemData['expiry_date'])
                        ? Carbon::parse($itemData['expiry_date'])->format('Y-m-d')
                        : null;
                    $baseBook = 0.0;
                }
            } else {
                $baseBook = (float) ($item->stocks->first()?->current_quantity ?? 0);
            }

            $bookQty = round($baseBook / $factor, 4);
            $diffQty = round($physicalQty - $bookQty, 4);

            $adjustment->items()->create([
                'item_id'                => $item->id,
                'item_unit_id'           => $itemUnit->id,
                'item_batch_id'          => $itemBatchId,
                'batch_number'           => $normalizedBatch,
                'expiry_date'            => $expiryStr,
                'book_quantity'          => $bookQty,
                'snapshot_book_quantity' => $bookQty,
                'physical_quantity'      => $physicalQty,
                'quantity_difference'    => $diffQty,
                'unit_cost'              => $unitCost,
                'counted_at'             => now(),
            ]);
        }
    }

    /**
     * ترحيل أسطر التسوية للمخزن والتشغيلات وتوليد القيد المحاسبي المتوازن
     *
     * @param  array<int, int>  $affectedBatchIds
     */
    private function postItemsToInventoryAndJournal(
        StockAdjustment $adjustment,
        array $items,
        int $userId,
        array $affectedBatchIds = [],
        ?string $movementNote = null
    ): StockAdjustment {
        $totalShortageValue = 0.00;
        $totalSurplusValue = 0.00;
        $newlyTouchedBatchIds = [];

        $itemIds = collect($items)->pluck('item_id')->unique()->toArray();
        $unitIds = collect($items)->pluck('item_unit_id')->unique()->toArray();

        $itemsCollection = Item::with(['baseUnit', 'units.unit'])->whereIn('id', $itemIds)->get()->keyBy('id');
        $itemUnitsCollection = ItemUnit::with('unit')->whereIn('id', $unitIds)->get()->keyBy('id');
        $storeModel = Store::find((int) $adjustment->store_id);
        $unitPolicy = app(StoreUnitPolicyService::class);

        foreach ($items as $itemData) {
            $item = $itemsCollection->get($itemData['item_id']);
            if (!$item) {
                throw new Exception('خطأ لوجستي: الصنف المحدد غير موجود في النظام.');
            }
            $this->assertItemIsStockable($item);

            $itemUnit = $itemUnitsCollection->get($itemData['item_unit_id']);
            if (!$itemUnit || $itemUnit->item_id !== $item->id) {
                throw new Exception('خطأ لوجستي: وحدة الصنف المحددة غير متطابقة.');
            }

            if ($storeModel && $storeModel->wholesale_only) {
                $unitPolicy->assertAllowedUnitForStore($storeModel, $item, $itemUnit);
            }

            $unitFactor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
            $unitName = $itemUnit->unit ? $itemUnit->unit->name : 'حبة';
            $baseUnitName = $item->baseUnit ? $item->baseUnit->name : $unitName;
            $physicalQty = (float) $itemData['physical_quantity'];
            $unitCost = (float) $itemData['unit_cost'];

            $resolvedBatchId = null;
            $normalizedBatch = null;
            $expiryStr = null;

            if ($item->usesBatchTracking()) {
                if (!empty($itemData['item_batch_id'])) {
                    $batch = $this->batchService->resolveExistingBatch(
                        $item->id,
                        (int) $adjustment->store_id,
                        (int) $itemData['item_batch_id']
                    );
                } else {
                    $baseUnitCost = round($unitCost / $unitFactor, 4);
                    $batch = $this->batchService->resolveBatchForInbound(
                        $item->id,
                        (int) $adjustment->store_id,
                        null,
                        $itemData['batch_number'] ?? null,
                        $itemData['expiry_date'] ?? null,
                        $baseUnitCost,
                        null
                    );
                }

                $resolvedBatchId = $batch->id;
                $normalizedBatch = $batch->batch_number;
                $expiryStr = $batch->expiry_date?->format('Y-m-d');
                $newlyTouchedBatchIds[] = $resolvedBatchId;

                $baseBookQty = (float) $batch->current_quantity;
            } else {
                $stock = ItemStock::where('item_id', $item->id)
                    ->where('store_id', $adjustment->store_id)
                    ->lockForUpdate()
                    ->first();

                $baseBookQty = $stock ? (float) $stock->current_quantity : 0.00;
            }

            // الفرق يُحسب بالوحدة الصغرى مباشرة حتى لا يتحول تقريب الوحدة الكبرى إلى كسر في الرصيد
            $bookQty = round($baseBookQty / $unitFactor, 4);
            $targetBaseQty = isset($itemData['physical_base_quantity'])
                ? (float) $itemData['physical_base_quantity']
                : $this->toBaseQuantity($physicalQty, $unitFactor);
            $baseDiff = round($targetBaseQty - $baseBookQty, 4);

            // كمية وزنية كسرية تطابق الدفتري بعد التقريب لا تُعد فرقاً جردياً
            $isWholeTarget = abs($targetBaseQty - round($targetBaseQty)) < 0.0001;
            if (!$isWholeTarget && abs($physicalQty - $bookQty) < 0.0001) {
                $baseDiff = 0.0000;
            }
            $qtyDifference = round($baseDiff / $unitFactor, 4);

            $movementPayload = $this->resolveMovementPayload(
                $qtyDifference,
                $baseDiff,
                $unitFactor,
                $unitName,
                $baseUnitName,
                $unitCost
            );

            $lineValue = abs($baseDiff * $unitCost / $unitFactor);
            if ($baseDiff < 0) {
                $totalShortageValue += $lineValue;
            } else {
                $totalSurplusValue += $lineValue;
            }

            $adjustment->items()->create([
                'item_id'                => $itemData['item_id'],
                'item_unit_id'           => $itemUnit->id,
                'item_batch_id'          => $resolvedBatchId,
                'batch_number'           => $normalizedBatch,
                'expiry_date'            => $expiryStr,
                'book_quantity'          => $bookQty,
                'snapshot_book_quantity' => $itemData['snapshot_book_quantity'] ?? $bookQty,
                'physical_quantity'      => $physicalQty,
                'quantity_difference'    => $qtyDifference,
                'unit_cost'              => $unitCost,
                'counted_at'             => $itemData['counted_at'] ?? now(),
            ]);

            $this->stockMovementService->recordMovement(
                $itemData['item_id'],
                $adjustment->store_id,
                $itemUnit->id,
                'adjustment',
                $adjustment->adjustment_number,
                $movementPayload['unit_name'],
                $movementPayload['quantity'],
                $movementPayload['unit_factor'],
                $movementPayload['unit_cost'],
                $movementNote ?? ('حركة تسوية تلقائية ناتجة عن مستند رقم: ' . $adjustment->adjustment_number),
                $userId,
                $resolvedBatchId
            );
        }

        if (!empty($affectedBatchIds) || !empty($newlyTouchedBatchIds)) {
            $this->batchService->assertBatchesNonNegative(
                array_merge($affectedBatchIds, $newlyTouchedBatchIds)
            );
        }

        $journalEntry = $this->generateAdjustmentJournal(
            $adjustment,
            round($totalShortageValue, 2),
            round($totalSurplusValue, 2),
            $userId
        );

        $adjustment->update([
            'status'           => StockAdjustment::STATUS_CONFIRMED,
            'journal_entry_id' => $journalEntry?->id,
            'confirmed_by'     => $adjustment->confirmed_by ?? $userId,
            'confirmed_at'     => $adjustment->confirmed_at ?? now(),
        ]);

        return $adjustment->refresh()->load($this->defaultRelations());
    }

    /**
     * تحديث أو دمج عدّ صنف غير خاضع للتشغيلات داخل مسودة التسوية الجردية
     */
    private function upsertStandardDraftLines(
        StockAdjustment $draft,
        Item $item,
        array $lines,
        $unitsById,
        ItemUnit $baseItemUnit,
        string $mode
    ): void {
        $existingLine = $draft->items()->where('item_id', $item->id)->first();
        $liveBaseBook = (float) ($item->stocks->first()?->current_quantity ?? 0);

        $incomingBaseQty = 0.0;
        $distinctUnitIds = [];
        $singleCost = null;

        foreach ($lines as $line) {
            /** @var ItemUnit|null $itemUnit */
            $itemUnit = $unitsById->get((int) $line['item_unit_id']);
            if (!$itemUnit) {
                throw new Exception("الوحدة المحددة لا تنتمي للصنف [{$item->name}].");
            }
            $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
            $incomingBaseQty += (float) $line['physical_quantity'] * $factor;
            $distinctUnitIds[] = $itemUnit->id;
            $singleCost = isset($line['unit_cost']) ? (float) $line['unit_cost'] : (float) $itemUnit->cost;
        }

        $distinctUnitIds = array_values(array_unique($distinctUnitIds));
        $snapshotBookBase = $liveBaseBook;
        $countedAt = now();

        if ($mode === 'add' && $existingLine) {
            $existingUnit = $unitsById->get($existingLine->item_unit_id) ?? $baseItemUnit;
            $existingFactor = (float) ($existingUnit->conversion_factor > 0 ? $existingUnit->conversion_factor : 1.0);
            $incomingBaseQty += $this->toBaseQuantity((float) $existingLine->physical_quantity, $existingFactor);

            if ($existingLine->snapshot_book_quantity !== null) {
                $snapshotBookBase = $this->toBaseQuantity((float) $existingLine->snapshot_book_quantity, $existingFactor);
            }
            $countedAt = $existingLine->counted_at ?? now();

            $targetUnit = (count($distinctUnitIds) === 1 && (int) $distinctUnitIds[0] === (int) $existingLine->item_unit_id)
                ? $existingUnit
                : $baseItemUnit;
        } else {
            $targetUnit = count($distinctUnitIds) === 1
                ? ($unitsById->get($distinctUnitIds[0]) ?? $baseItemUnit)
                : $baseItemUnit;
        }

        $targetUnit = $this->resolveExactCountingUnit($item, $targetUnit, $baseItemUnit, $incomingBaseQty, $snapshotBookBase);
        $targetFactor = (float) ($targetUnit->conversion_factor > 0 ? $targetUnit->conversion_factor : 1.0);
        $physicalQty = round($incomingBaseQty / $targetFactor, 4);
        $bookQty = round($snapshotBookBase / $targetFactor, 4);
        $diffQty = round($physicalQty - $bookQty, 4);
        $unitCost = $this->resolveDraftUnitCost($targetUnit, $distinctUnitIds, $singleCost, $unitsById);

        $draft->items()->where('item_id', $item->id)->delete();

        $draft->items()->create([
            'item_id'                => $item->id,
            'item_unit_id'           => $targetUnit->id,
            'book_quantity'          => $bookQty,
            'snapshot_book_quantity' => $bookQty,
            'physical_quantity'      => $physicalQty,
            'quantity_difference'    => $diffQty,
            'unit_cost'              => $unitCost,
            'counted_at'             => $countedAt,
        ]);
    }

    /**
     * تحديث أو دمج عدّ تشغيلات صنف خاضع للتشغيلات داخل مسودة التسوية الجردية
     */
    private function upsertBatchDraftLines(
        StockAdjustment $draft,
        Item $item,
        array $lines,
        $unitsById,
        ItemUnit $baseItemUnit,
        string $mode
    ): void {
        if ($mode === 'replace') {
            $draft->items()->where('item_id', $item->id)->delete();
        }

        $grouped = [];
        foreach ($lines as $line) {
            /** @var ItemUnit|null $itemUnit */
            $itemUnit = $unitsById->get((int) $line['item_unit_id']);
            if (!$itemUnit) {
                throw new Exception("الوحدة المحددة لا تنتمي للصنف [{$item->name}].");
            }
            $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);

            $itemBatchId = !empty($line['item_batch_id']) ? (int) $line['item_batch_id'] : null;
            $batch = null;

            if ($itemBatchId !== null) {
                $batch = $this->batchService->resolveExistingBatch($item->id, (int) $draft->store_id, $itemBatchId);
                $normalizedBatch = $batch->batch_number;
                $expiryStr = $batch->expiry_date?->format('Y-m-d');
                $key = "id:{$batch->id}";
            } else {
                $rawBatch = trim((string) ($line['batch_number'] ?? ''));
                if ($rawBatch === '' || empty($line['expiry_date'])) {
                    throw new Exception("يجب تحديد التشغيلة أو إدخال رقم التشغيلة وتاريخ الصلاحية للصنف [{$item->name}].");
                }
                $normalizedBatch = ItemBatch::normalizeBatchNumber($rawBatch);
                $expiryStr = Carbon::parse($line['expiry_date'])->format('Y-m-d');
                $key = "new:{$normalizedBatch}|{$expiryStr}";
            }

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'item_batch_id' => $batch?->id,
                    'batch_number'  => $normalizedBatch,
                    'expiry_date'   => $expiryStr,
                    'live_base'     => $batch ? (float) $batch->current_quantity : 0.0,
                    'incoming_base' => 0.0,
                    'unit_ids'      => [],
                    'single_cost'   => null,
                ];
            }

            $grouped[$key]['incoming_base'] += (float) $line['physical_quantity'] * $factor;
            $grouped[$key]['unit_ids'][] = $itemUnit->id;
            $grouped[$key]['single_cost'] = isset($line['unit_cost']) ? (float) $line['unit_cost'] : (float) $itemUnit->cost;
        }

        foreach ($grouped as $data) {
            $existing = null;
            if ($mode === 'add') {
                $existingQuery = $draft->items()->where('item_id', $item->id);
                if ($data['item_batch_id'] !== null) {
                    $existing = $existingQuery->where('item_batch_id', $data['item_batch_id'])->first();
                } else {
                    $existing = $existingQuery
                        ->whereNull('item_batch_id')
                        ->where('batch_number', $data['batch_number'])
                        ->whereDate('expiry_date', $data['expiry_date'])
                        ->first();
                }
            }

            $distinctUnits = array_values(array_unique($data['unit_ids']));
            $totalBaseQty = $data['incoming_base'];
            $snapshotBookBase = $data['live_base'];
            $countedAt = now();

            if ($existing) {
                $existingUnit = $unitsById->get($existing->item_unit_id) ?? $baseItemUnit;
                $existingFactor = (float) ($existingUnit->conversion_factor > 0 ? $existingUnit->conversion_factor : 1.0);
                $totalBaseQty += $this->toBaseQuantity((float) $existing->physical_quantity, $existingFactor);

                if ($existing->snapshot_book_quantity !== null) {
                    $snapshotBookBase = $this->toBaseQuantity((float) $existing->snapshot_book_quantity, $existingFactor);
                }
                $countedAt = $existing->counted_at ?? now();

                $targetUnit = (count($distinctUnits) === 1 && (int) $distinctUnits[0] === (int) $existing->item_unit_id)
                    ? $existingUnit
                    : $baseItemUnit;
            } else {
                $targetUnit = count($distinctUnits) === 1
                    ? ($unitsById->get($distinctUnits[0]) ?? $baseItemUnit)
                    : $baseItemUnit;
            }

            $targetUnit = $this->resolveExactCountingUnit($item, $targetUnit, $baseItemUnit, $totalBaseQty, $snapshotBookBase);
            $targetFactor = (float) ($targetUnit->conversion_factor > 0 ? $targetUnit->conversion_factor : 1.0);
            $physicalQty = round($totalBaseQty / $targetFactor, 4);
            $bookQty = round($snapshotBookBase / $targetFactor, 4);
            $diffQty = round($physicalQty - $bookQty, 4);
            $unitCost = $this->resolveDraftUnitCost($targetUnit, $distinctUnits, $data['single_cost'], $unitsById);

            $payload = [
                'item_id'                => $item->id,
                'item_unit_id'           => $targetUnit->id,
                'item_batch_id'          => $data['item_batch_id'],
                'batch_number'           => $data['batch_number'],
                'expiry_date'            => $data['expiry_date'],
                'book_quantity'          => $bookQty,
                'snapshot_book_quantity' => $bookQty,
                'physical_quantity'      => $physicalQty,
                'quantity_difference'    => $diffQty,
                'unit_cost'              => $unitCost,
                'counted_at'             => $countedAt,
            ];

            if ($existing) {
                $existing->update($payload);
            } else {
                $draft->items()->create($payload);
            }
        }
    }

    /**
     * رصد كافة الأصناف (والتشغيلات) المخزنية ذات الرصيد الموجب في المخزن ولم تُجرد داخل المسودة
     *
     * @param  array<int, int>  $countedItemIds
     * @param  array<int, int>  $countedBatchIds
     * @return array<int, array<string, mixed>>
     */
    private function findUncountedWithStock(int $storeId, array $countedItemIds, array $countedBatchIds): array
    {
        $results = [];
        $storeModel = Store::find($storeId);
        $unitPolicy = app(StoreUnitPolicyService::class);

        $stocks = ItemStock::with(['item.units.unit', 'item.baseUnit'])
            ->where('store_id', $storeId)
            ->where('current_quantity', '>', 0.0001)
            ->whereHas('item', function ($q) {
                $q->where('item_type', '!=', 'service')
                  ->where(function ($c) {
                      $c->where('is_composite', false)->orWhereNull('is_composite');
                  });
            })
            ->get();

        foreach ($stocks as $stock) {
            $item = $stock->item;
            if (!$item) {
                continue;
            }

            $baseUnit = ($storeModel && $storeModel->wholesale_only)
                ? ($unitPolicy->resolveWholesaleUnit($item) ?? $item->units->sortBy('conversion_factor')->first())
                : ($item->units->first(fn (ItemUnit $u) => (int) $u->unit_id === (int) $item->base_unit_id && abs((float) $u->conversion_factor - 1.0) < 0.0001)
                    ?? $item->units->sortBy('conversion_factor')->first());
            if (!$baseUnit) {
                continue;
            }

            $unitFactor = (float) ($baseUnit->conversion_factor > 0 ? $baseUnit->conversion_factor : 1.0);

            if ($item->usesBatchTracking()) {
                $batches = ItemBatch::where('store_id', $storeId)
                    ->where('item_id', $item->id)
                    ->where('current_quantity', '>', 0.0001)
                    ->when(!empty($countedBatchIds), fn ($q) => $q->whereNotIn('id', $countedBatchIds))
                    ->orderBy('expiry_date', 'asc')
                    ->get();

                foreach ($batches as $batch) {
                    $qty = round((float) $batch->current_quantity / $unitFactor, 4);
                    $cost = (float) $baseUnit->cost;
                    $results[] = [
                        'item_id'           => $item->id,
                        'item_name'         => $item->name,
                        'base_item_unit_id' => $baseUnit->id,
                        'unit_name'         => $baseUnit->unit?->name ?? $item->baseUnit?->name,
                        'item_batch_id'     => $batch->id,
                        'batch_number'      => $batch->batch_number,
                        'expiry_date'       => $batch->expiry_date?->format('Y-m-d'),
                        'book_quantity'     => $qty,
                        'unit_cost'         => $cost,
                        'estimated_value'   => round($qty * $cost, 2),
                    ];
                }
            } else {
                if (in_array($item->id, $countedItemIds, true)) {
                    continue;
                }

                $qty = round((float) $stock->current_quantity / $unitFactor, 4);
                $cost = (float) $baseUnit->cost;
                $results[] = [
                    'item_id'           => $item->id,
                    'item_name'         => $item->name,
                    'base_item_unit_id' => $baseUnit->id,
                    'unit_name'         => $baseUnit->unit?->name ?? $item->baseUnit?->name,
                    'item_batch_id'     => null,
                    'batch_number'      => null,
                    'expiry_date'       => null,
                    'book_quantity'     => $qty,
                    'unit_cost'         => $cost,
                    'estimated_value'   => round($qty * $cost, 2),
                ];
            }
        }

        return $results;
    }

    /**
     * التحقق من أن الصنف مخزني وقابل للجرد (استبعاد الخدمات والأصناف التجميعية)
     */
    private function assertItemIsStockable(Item $item): void
    {
        if ($item->item_type === 'service' || $item->is_composite) {
            throw new Exception("لا يمكن إجراء جرد أو تسوية للصنف [{$item->name}] لأنه خدمة أو صنف تجميعي غير مخزني.");
        }
    }

    /**
     * جلب الوحدة الأساسية الصغرى للصنف من مصفوفة وحداته
     */
    private function resolveBaseItemUnit(Item $item): ItemUnit
    {
        $base = $item->units->first(fn (ItemUnit $u) => (int) $u->unit_id === (int) $item->base_unit_id && abs((float) $u->conversion_factor - 1.0) < 0.0001)
            ?? $item->units->sortBy('conversion_factor')->first();

        if (!$base) {
            throw new Exception("الصنف [{$item->name}] لا يحتوي على وحدات قياس معرفة.");
        }

        return $base;
    }

    /**
     * الرصيد الدفتري الحالي المقابل لسطر المسودة بالوحدة الصغرى
     *
     * التشغيلة الجديدة لم تُنشأ بعد فرصيدها الدفتري صفر، ولا تُقارن برصيد الصنف الكلي في المخزن
     */
    private function resolveLiveBaseQuantity(StockAdjustmentItem $line, float $storeStock): float
    {
        if (!$line->item || !$line->item->usesBatchTracking()) {
            return $storeStock;
        }

        if ($line->item_batch_id === null) {
            return 0.0;
        }

        return $line->batch ? (float) $line->batch->current_quantity : $storeStock;
    }

    /**
     * أقصى فرق بالوحدة الصغرى يمكن أن ينتج عن حفظ الكمية بأربع خانات عشرية بوحدة أكبر
     */
    private function roundingTolerance(float $factor): float
    {
        return ($factor * 0.00005) + 0.000001;
    }

    /**
     * تحويل كمية محفوظة بوحدة ما إلى الوحدة الصغرى مع إزالة أثر التقريب (2.4167 كرتونة × 12 = 29 وليس 29.0004)
     */
    private function toBaseQuantity(float $quantity, float $factor): float
    {
        $raw = $quantity * $factor;
        $nearestWhole = round($raw);

        return abs($raw - $nearestWhole) <= $this->roundingTolerance($factor)
            ? $nearestWhole
            : round($raw, 4);
    }

    /**
     * اختيار وحدة تمثل المعدود والدفتري معاً بدون كسور: الوحدة المدخلة إن أمكن،
     * وإلا الوحدة الصغرى، أو أكبر وحدة جملة مناسبة داخل مخازن الجملة
     */
    private function resolveExactCountingUnit(
        Item $item,
        ItemUnit $preferredUnit,
        ItemUnit $baseItemUnit,
        float $physicalBase,
        float $bookBase
    ): ItemUnit {
        $unitPolicy = app(StoreUnitPolicyService::class);
        $fits = fn (ItemUnit $unit) => $unitPolicy->isExactMultiple($physicalBase, (float) $unit->conversion_factor)
            && $unitPolicy->isExactMultiple($bookBase, (float) $unit->conversion_factor);

        if ($fits($preferredUnit)) {
            return $preferredUnit;
        }

        if ((float) $baseItemUnit->conversion_factor <= 1.0) {
            return $baseItemUnit;
        }

        $allowedUnits = $unitPolicy->resolveAllowedWholesaleUnits($item)
            ->sortByDesc('conversion_factor')
            ->values();

        return $allowedUnits->first($fits) ?? $allowedUnits->last() ?? $baseItemUnit;
    }

    /**
     * تكلفة سطر المسودة بالوحدة المعتمدة: المدخلة إن كانت لنفس الوحدة، ثم تكلفة الكرت، ثم المشتقة بمعامل التحويل
     *
     * @param  array<int, int>  $enteredUnitIds
     */
    private function resolveDraftUnitCost(ItemUnit $targetUnit, array $enteredUnitIds, ?float $enteredCost, $unitsById): float
    {
        $enteredUnit = count($enteredUnitIds) === 1 ? $unitsById->get($enteredUnitIds[0]) : null;
        if (!$enteredUnit || $enteredCost === null) {
            return (float) $targetUnit->cost;
        }

        if ((int) $enteredUnit->id === (int) $targetUnit->id) {
            return $enteredCost;
        }

        if ((float) $targetUnit->cost > 0) {
            return (float) $targetUnit->cost;
        }

        $enteredFactor = (float) ($enteredUnit->conversion_factor > 0 ? $enteredUnit->conversion_factor : 1.0);
        $targetFactor = (float) ($targetUnit->conversion_factor > 0 ? $targetUnit->conversion_factor : 1.0);

        return round($enteredCost / $enteredFactor * $targetFactor, 4);
    }

    /**
     * ضمان عدم نشوء فروقات كسرية في الرصيد عند تسوية أو إتلاف كمية بالوحدة الكبرى
     *
     * @return array{quantity: float, unit_factor: float, unit_name: string, unit_cost: float}
     */
    protected function resolveMovementPayload(
        float $qtyDifference,
        float $baseDiff,
        float $unitFactor,
        string $unitName,
        string $baseUnitName,
        float $unitCost
    ): array {
        $safeFactor = $unitFactor > 0 ? $unitFactor : 1.0;
        $reconstructedBase = round($qtyDifference * $safeFactor, 4);

        if (abs($reconstructedBase - $baseDiff) <= 0.00001) {
            return [
                'quantity'    => $qtyDifference,
                'unit_factor' => $safeFactor,
                'unit_name'   => $unitName,
                'unit_cost'   => $unitCost,
            ];
        }

        return [
            'quantity'    => $baseDiff,
            'unit_factor' => 1.0,
            'unit_name'   => $baseUnitName,
            'unit_cost'   => round($unitCost / $safeFactor, 4),
        ];
    }

    /**
     * محرك توليد وتوجيه قيود التسويات آلياً لشجرة الحسابات التجميعية الثابتة والـ Sub-ledgers للمخازن
     */
    private function generateAdjustmentJournal(StockAdjustment $adjustment, float $shortage, float $surplus, int $userId): ?JournalEntry
    {
        if ($shortage == 0 && $surplus == 0) {
            return null;
        }

        $inventoryAccount       = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $shortageExpenseAccount = Account::where('code', Account::CODE_SHORTAGE_EXPENSE)->firstOrFail();
        $surplusIncomeAccount   = Account::where('code', Account::CODE_SURPLUS_INCOME)->firstOrFail();

        if (!$inventoryAccount || !$shortageExpenseAccount || !$surplusIncomeAccount) {
            throw new Exception('فشل التوجيه المحاسبي: يجب تهيئة أكواد الحسابات السيادية للمخازن والمصروفات والإيرادات أولاً.');
        }

        // العجز والفائض يُنسبان لمركز تكلفة المخزن المجرود (إن وُجد) مع بقاء القيد متوازناً داخل المركز نفسه
        $costCenterId = Store::whereKey($adjustment->store_id)->value('cost_center_id');

        $lines = [];

        if ($shortage > 0) {
            $lines[] = [
                'account_id'      => $shortageExpenseAccount->id,
                'cost_center_id'  => $costCenterId,
                'sub_ledger_type' => null,
                'sub_ledger_id'   => null,
                'debit'           => $shortage,
                'credit'          => 0.00,
                'line_notes'      => 'إثبات مصروف خسائر عجز الجرد الفعلي لمستند رقم: ' . $adjustment->adjustment_number,
            ];

            $lines[] = [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $costCenterId,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $adjustment->store_id,
                'debit'           => 0.00,
                'credit'          => $shortage,
                'line_notes'      => 'تخفيض قيمة المخازن بموجب عجز جرد مستند: ' . $adjustment->adjustment_number,
            ];
        }

        if ($surplus > 0) {
            $lines[] = [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $costCenterId,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $adjustment->store_id,
                'debit'           => $surplus,
                'credit'          => 0.00,
                'line_notes'      => 'زيادة قيمة وتقييم المخازن بموجب فائض جرد مستند: ' . $adjustment->adjustment_number,
            ];

            $lines[] = [
                'account_id'      => $surplusIncomeAccount->id,
                'cost_center_id'  => $costCenterId,
                'sub_ledger_type' => null,
                'sub_ledger_id'   => null,
                'debit'           => 0.00,
                'credit'          => $surplus,
                'line_notes'      => 'إثبات أرباح وفائض الجرد الفعلي لمستند رقم: ' . $adjustment->adjustment_number,
            ];
        }

        return $this->journalEntryService->createEntry([
            'entry_number' => $adjustment->adjustment_number,
            'entry_date'   => Carbon::parse($adjustment->adjustment_date)->format('Y-m-d'),
            'type'         => 'journal',
            'notes'        => $adjustment->notes ?? 'قيد تلقائي ناتج عن تسوية الفروقات الجردية للمستودع المطور',
            'user_id'      => $userId,
            'lines'        => $lines
        ]);
    }
}
