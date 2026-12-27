<?php

namespace App\Services;

use App\Models\OpeningStock;
use App\Models\OpeningStockItem;
use App\Models\JournalEntry;
use App\Models\Account;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Store;
use App\Services\StockMovementService;
use App\Services\JournalEntryService;
use App\Services\BatchStockService;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Exception;

class OpeningStockService
{
    protected StockMovementService $stockService;
    protected JournalEntryService $journalService;
    protected BatchStockService $batchService;

    public function __construct(
        StockMovementService $stockService,
        JournalEntryService $journalService,
        BatchStockService $batchService
    ) {
        $this->stockService = $stockService;
        $this->journalService = $journalService;
        $this->batchService = $batchService;
    }

    /**
     * العلاقات القياسية المحملة لمستندات بضاعة أول المدة
     */
    public function defaultRelations(): array
    {
        return [
            'items.item.units.unit',
            'items.item.stocks',
            'items.batch',
            'items.itemUnit.unit',
            'store',
            'user',
            'confirmedBy',
            'journalEntry',
        ];
    }

    /**
     * إنشاء مستند بضاعة أول مدة جديد (مسودة أو مؤكد مع توليد الأثر اللوجستي والمالي فوراً)
     */
    public function createOpeningStock(array $data, int $userId): OpeningStock
    {
        $status = ($data['status'] ?? OpeningStock::STATUS_CONFIRMED) === OpeningStock::STATUS_DRAFT
            ? OpeningStock::STATUS_DRAFT
            : OpeningStock::STATUS_CONFIRMED;

        return DB::transaction(function () use ($data, $userId, $status) {
            // 1. إنشاء رأس مستند بضاعة أول المدة
            $openingStock = OpeningStock::create([
                'store_id'     => $data['store_id'],
                'opening_date' => $data['opening_date'],
                'status'       => $status,
                'notes'        => $data['notes'] ?? null,
                'user_id'      => $userId,
            ]);

            if ($status === OpeningStock::STATUS_DRAFT) {
                $this->syncDraftItems($openingStock, $data['items']);

                return $openingStock->load($this->defaultRelations());
            }

            return $this->postItemsToInventoryAndJournal($openingStock, $data['items'], $userId);
        });
    }

    /**
     * تعديل مستند بضاعة أول مدة قائم (مسودة بدون أثر، أو مؤكد مع تصفية الأثر القديم وإعادة بنائه)
     */
    public function updateOpeningStock(OpeningStock $openingStock, array $data, int $userId): OpeningStock
    {
        return DB::transaction(function () use ($openingStock, $data, $userId) {
            if ($openingStock->isDraft()) {
                $openingStock->items()->delete();
                $openingStock->update([
                    'store_id'     => $data['store_id'],
                    'opening_date' => $data['opening_date'],
                    'notes'        => $data['notes'] ?? null,
                    'user_id'      => $userId,
                ]);

                $this->syncDraftItems($openingStock, $data['items']);

                if (($data['status'] ?? OpeningStock::STATUS_DRAFT) === OpeningStock::STATUS_CONFIRMED) {
                    return $this->confirmOpeningStock($openingStock, $userId);
                }

                return $openingStock->refresh()->load($this->defaultRelations());
            }

            // 1. تصفية ومسح أسطر الحركات المخزنية القديمة بالكامل واستلام التشغيلات المتأثرة
            $affectedBatchIds = $this->stockService->clearDocumentMovements($openingStock->opening_number);

            // 2. معالجة القيد المالي القديم بحسم هندسي صلب لمنع تعليق المفتاح الفريد لقاعدة البيانات
            if ($openingStock->journal_entry_id) {
                $oldEntry = JournalEntry::find($openingStock->journal_entry_id);
                if ($oldEntry) {
                    $this->journalService->deleteEntry($oldEntry);
                    $oldEntry->forceDelete();
                }
            }

            // 3. تصفية أسطر المستند الجاري القديمة
            $openingStock->items()->delete();

            // 4. تحديث بيانات رأس المستند
            $openingStock->update([
                'store_id'     => $data['store_id'],
                'opening_date' => $data['opening_date'],
                'notes'        => $data['notes'] ?? null,
                'user_id'      => $userId,
            ]);

            $result = $this->postItemsToInventoryAndJournal(
                $openingStock,
                $data['items'],
                $userId,
                $affectedBatchIds,
                false
            );

            return $result;
        });
    }

    /**
     * حذف مستند بضاعة أول مدة ناعماً (المسودة تُحذف مباشرة دون عكس حركات)
     */
    public function deleteOpeningStock(OpeningStock $openingStock): void
    {
        DB::transaction(function () use ($openingStock) {
            if ($openingStock->isDraft()) {
                $openingStock->delete();

                return;
            }

            // منع الحذف إذا تم صرف كميات بالفعل من أي تشغيلة أُنشئت في هذا المستند
            $this->batchService->assertDocumentBatchesCanReverse($openingStock->opening_number);

            $this->stockService->clearDocumentMovements($openingStock->opening_number);

            if ($openingStock->journal_entry_id) {
                $oldEntry = JournalEntry::find($openingStock->journal_entry_id);
                if ($oldEntry) {
                    $this->journalService->deleteEntry($oldEntry);
                }
            }

            $openingStock->delete();
        });
    }

    /**
     * جلب مسودة بضاعة أول المدة المفتوحة للمخزن أو إنشاء واحدة جديدة لجلسة الجرد السريع
     */
    public function getOrCreateActiveDraft(int $storeId, int $userId): OpeningStock
    {
        $draft = OpeningStock::where('store_id', $storeId)
            ->where('status', OpeningStock::STATUS_DRAFT)
            ->latest('id')
            ->first();

        if (!$draft) {
            $draft = $this->createQuickCountDraft($storeId, $userId);
        }

        return $draft->load($this->defaultRelations());
    }

    /**
     * جلب مسودة أول المدة الجارية للمخزن (التي بها أصناف فقط) دون إنشاء أي مستند
     */
    public function findActiveDraft(int $storeId): ?OpeningStock
    {
        return OpeningStock::where('store_id', $storeId)
            ->where('status', OpeningStock::STATUS_DRAFT)
            ->whereHas('items')
            ->with($this->defaultRelations())
            ->latest('id')
            ->first();
    }

    /**
     * حفظ صنف في المسودة الجارية للمخزن، وفتح المسودة مع أول صنف فقط ضمن نفس العملية
     *
     * @return array{opening_stock: OpeningStock, warnings: array<int, string>}
     */
    public function saveItemToActiveDraft(int $storeId, array $data, int $userId): array
    {
        return DB::transaction(function () use ($storeId, $data, $userId) {
            // قفل المخزن يمنع فتح مسودتين إذا بدأ مستخدمان الجرد في نفس اللحظة
            Store::lockForUpdate()->findOrFail($storeId);

            $draft = $this->findActiveDraft($storeId) ?? $this->createQuickCountDraft($storeId, $userId);

            return $this->upsertDraftItem($draft, $data, $userId);
        });
    }

    /**
     * إنشاء رأس مسودة أول المدة لجلسة الجرد السريع بتاريخ لحظة بدء العدّ
     */
    private function createQuickCountDraft(int $storeId, int $userId): OpeningStock
    {
        return OpeningStock::create([
            'store_id'     => $storeId,
            'opening_date' => now(),
            'status'       => OpeningStock::STATUS_DRAFT,
            'notes'        => 'جلسة جرد سريع - بضاعة أول المدة',
            'user_id'      => $userId,
        ]);
    }

    /**
     * حفظ أو تحديث أو جمع صنف داخل مسودة بضاعة أول المدة لحظياً (بدون أي أثر مخزني أو مالي)
     *
     * @return array{opening_stock: OpeningStock, warnings: array<int, string>}
     */
    public function upsertDraftItem(OpeningStock $draft, array $data, int $userId): array
    {
        return DB::transaction(function () use ($draft, $data, $userId) {
            /** @var OpeningStock $lockedDraft */
            $lockedDraft = OpeningStock::lockForUpdate()->findOrFail($draft->id);
            if (!$lockedDraft->isDraft()) {
                throw new Exception('لا يمكن تعديل أصناف مستند بضاعة أول مدة تم اعتماده وترحيله مسبقاً.');
            }

            $item = Item::with(['units.unit', 'baseUnit', 'stocks' => fn ($q) => $q->where('store_id', $lockedDraft->store_id)])
                ->findOrFail((int) $data['item_id']);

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

            $warnings = [];
            $existingStockQty = (float) ($item->stocks->first()?->current_quantity ?? 0);
            if ($existingStockQty > 0.0001) {
                $qtyLabel = $unitPolicy->formatErrorStockLabel($storeModel, $item, $existingStockQty);
                $warnings[] = "تنبيه: هذا الصنف لديه رصيد حالي ({$qtyLabel}) في هذا المخزن؛ بضاعة أول المدة ستُضاف فوقه.";
            }

            if ($usesBatch) {
                $this->upsertBatchDraftLines($lockedDraft, $item, $lines, $unitsById, $baseItemUnit, $mode);
            } else {
                $this->upsertStandardDraftLines($lockedDraft, $item, $lines, $unitsById, $mode);
            }

            $lockedDraft->update(['user_id' => $userId]);

            return [
                'opening_stock' => $lockedDraft->refresh()->load($this->defaultRelations()),
                'warnings'      => $warnings,
            ];
        });
    }

    /**
     * حذف سطر صنف محدد من مسودة بضاعة أول المدة (وتُحذف المسودة نفسها ويُعاد null عند حذف آخر سطر)
     */
    public function removeDraftItem(OpeningStock $draft, int $lineId): ?OpeningStock
    {
        return DB::transaction(function () use ($draft, $lineId) {
            /** @var OpeningStock $lockedDraft */
            $lockedDraft = OpeningStock::lockForUpdate()->findOrFail($draft->id);
            if (!$lockedDraft->isDraft()) {
                throw new Exception('لا يمكن حذف أسطر من مستند بضاعة أول مدة معتمد.');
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
     * اعتماد وترحيل مسودة بضاعة أول المدة بالكامل وتوليد قيد محاسبي واحد متوازن
     */
    public function confirmOpeningStock(OpeningStock $draft, int $userId, array $options = []): OpeningStock
    {
        return DB::transaction(function () use ($draft, $userId, $options) {
            /** @var OpeningStock $lockedDraft */
            $lockedDraft = OpeningStock::lockForUpdate()->findOrFail($draft->id);
            if (!$lockedDraft->isDraft()) {
                throw new Exception('تم اعتماد وترحيل مستند بضاعة أول المدة هذا مسبقاً.');
            }

            $draftItems = $lockedDraft->items()->get();
            if ($draftItems->isEmpty()) {
                throw new Exception('لا يمكن اعتماد مسودة بضاعة أول مدة فارغة بدون أصناف.');
            }

            $headerUpdates = [];
            if (!empty($options['opening_date'])) {
                $headerUpdates['opening_date'] = $options['opening_date'];
            }
            if (array_key_exists('notes', $options) && $options['notes'] !== null) {
                $headerUpdates['notes'] = $options['notes'];
            }
            if (!empty($headerUpdates)) {
                $lockedDraft->update($headerUpdates);
            }

            $itemsPayload = $draftItems->map(fn (OpeningStockItem $line) => [
                'item_id'       => $line->item_id,
                'item_unit_id'  => $line->item_unit_id,
                'item_batch_id' => $line->item_batch_id,
                'batch_number'  => $line->batch_number,
                'expiry_date'   => $line->expiry_date?->format('Y-m-d'),
                'quantity'      => (float) $line->quantity,
                'unit_cost'     => (float) $line->unit_cost,
            ])->all();

            // مسح السطور المؤقتة وإعادة إنشائها بعد ربط التشغيلات وتوليد الحركات والقيد الموحد
            $lockedDraft->items()->delete();

            return $this->postItemsToInventoryAndJournal($lockedDraft, $itemsPayload, $userId);
        });
    }

    /**
     * حفظ سطور المسودة بدون توليد حركات مخزنية أو تشغيلات أو قيود محاسبية
     */
    private function syncDraftItems(OpeningStock $openingStock, array $items): void
    {
        $itemIds = collect($items)->pluck('item_id')->unique()->all();
        $unitIds = collect($items)->pluck('item_unit_id')->unique()->all();

        $itemsMap = Item::whereIn('id', $itemIds)->get()->keyBy('id');
        $unitsMap = ItemUnit::whereIn('id', $unitIds)->get()->keyBy('id');

        foreach ($items as $itemData) {
            /** @var Item|null $item */
            $item = $itemsMap->get((int) $itemData['item_id']);
            if (!$item) {
                throw new Exception('خطأ لوجستي: الصنف المحدد غير موجود في شجرة الأصناف.');
            }
            $this->assertItemIsStockable($item);

            /** @var ItemUnit|null $itemUnit */
            $itemUnit = $unitsMap->get((int) $itemData['item_unit_id']);
            if (!$itemUnit || $itemUnit->item_id !== $item->id) {
                throw new Exception('خطأ لوجستي: وحدة الصنف المحددة غير متطابقة.');
            }

            $qty = (float) $itemData['quantity'];
            $cost = (float) $itemData['unit_cost'];
            $normalizedBatch = null;
            $expiryStr = null;

            if ($item->usesBatchTracking()) {
                $rawBatch = trim((string) ($itemData['batch_number'] ?? ''));
                $normalizedBatch = $rawBatch !== '' ? ItemBatch::normalizeBatchNumber($rawBatch) : null;
                $expiryStr = !empty($itemData['expiry_date'])
                    ? Carbon::parse($itemData['expiry_date'])->format('Y-m-d')
                    : null;
            }

            $openingStock->items()->create([
                'item_id'       => $item->id,
                'item_unit_id'  => $itemUnit->id,
                'item_batch_id' => $itemData['item_batch_id'] ?? null,
                'batch_number'  => $normalizedBatch,
                'expiry_date'   => $expiryStr,
                'quantity'      => $qty,
                'unit_cost'     => $cost,
                'subtotal'      => round($qty * $cost, 2),
            ]);
        }
    }

    /**
     * ترحيل السطور إلى المخزن والتشغيلات وتوليد القيد المحاسبي الموحد
     *
     * @param  array<int, int>  $affectedBatchIds
     */
    private function postItemsToInventoryAndJournal(
        OpeningStock $openingStock,
        array $items,
        int $userId,
        array $affectedBatchIds = [],
        bool $updateZeroCost = true
    ): OpeningStock {
        $totalValue = 0.00;
        $newlyTouchedBatchIds = [];
        $storeModel = Store::find((int) $openingStock->store_id);
        $unitPolicy = app(StoreUnitPolicyService::class);

        foreach ($items as $itemData) {
            $item = Item::with(['baseUnit', 'units.unit'])->find($itemData['item_id']);
            if (!$item) {
                throw new Exception('خطأ لوجستي: الصنف المحدد غير موجود في شجرة الأصناف.');
            }
            $this->assertItemIsStockable($item);

            $itemUnit = ItemUnit::with('unit')
                ->where('item_id', $item->id)
                ->where('id', $itemData['item_unit_id'])
                ->firstOrFail();

            if ($storeModel && $storeModel->wholesale_only) {
                $unitPolicy->assertAllowedUnitForStore($storeModel, $item, $itemUnit);
            }

            $unitFactor = (float) $itemUnit->conversion_factor;
            $unitName = $itemUnit->unit ? $itemUnit->unit->name : 'حبة';

            $qty = (float) $itemData['quantity'];
            $cost = (float) $itemData['unit_cost'];
            $lineSubtotal = round($qty * $cost, 2);
            $totalValue += $lineSubtotal;

            $resolvedBatchId = null;
            $normalizedBatch = null;
            $expiryStr = null;

            if ($item->usesBatchTracking()) {
                $baseUnitCost = $unitFactor > 0 ? round($cost / $unitFactor, 4) : $cost;

                $batch = $this->batchService->resolveBatchForInbound(
                    $item->id,
                    (int) $openingStock->store_id,
                    null,
                    $itemData['batch_number'] ?? null,
                    $itemData['expiry_date'] ?? null,
                    $baseUnitCost,
                    null
                );

                $resolvedBatchId = $batch->id;
                $normalizedBatch = $batch->batch_number;
                $expiryStr = $batch->expiry_date?->format('Y-m-d');
                $newlyTouchedBatchIds[] = $resolvedBatchId;
            }

            $openingStock->items()->create([
                'item_id'       => $item->id,
                'item_unit_id'  => $itemUnit->id,
                'item_batch_id' => $resolvedBatchId,
                'batch_number'  => $normalizedBatch,
                'expiry_date'   => $expiryStr,
                'quantity'      => $qty,
                'unit_cost'     => $cost,
                'subtotal'      => $lineSubtotal,
            ]);

            $this->stockService->recordMovement(
                $item->id,
                $openingStock->store_id,
                $itemUnit->id,
                'opening_stock',
                $openingStock->opening_number,
                $unitName,
                $qty,
                $unitFactor,
                $cost,
                $openingStock->notes ?? 'حركة إدخال أرصدة بضاعة أول المدة التأسيسية',
                $userId,
                $resolvedBatchId
            );
        }

        if ($updateZeroCost) {
            $this->fillMissingUnitCosts($items);
        }

        if (!empty($affectedBatchIds) || !empty($newlyTouchedBatchIds)) {
            $this->batchService->assertBatchesNonNegative(
                array_merge($affectedBatchIds, $newlyTouchedBatchIds)
            );
        }

        $journalEntry = $this->generateOpeningStockJournal($openingStock, round($totalValue, 2), $userId);
        $openingStock->update([
            'status'           => OpeningStock::STATUS_CONFIRMED,
            'journal_entry_id' => $journalEntry->id,
            'confirmed_by'     => $openingStock->confirmed_by ?? $userId,
            'confirmed_at'     => $openingStock->confirmed_at ?? now(),
        ]);

        return $openingStock->refresh()->load($this->defaultRelations());
    }

    /**
     * إكمال تكلفة وحدات الصنف الصفرية من التكلفة المدخلة في أول المدة دون المساس بأي تكلفة قائمة
     *
     * تكلفة المبيعات وتقرير المخزون تُحسب من الوحدة الصغرى، وهي لا تظهر في مخازن الجملة؛
     * لذلك تُشتق بقية الوحدات من تكلفة أكبر وحدة مدخلة (الأدق عند القسمة على معامل التحويل).
     */
    private function fillMissingUnitCosts(array $items): void
    {
        $pricedLines = collect($items)
            ->filter(fn (array $line) => (float) $line['unit_cost'] > 0)
            ->groupBy(fn (array $line) => (int) $line['item_id']);

        if ($pricedLines->isEmpty()) {
            return;
        }

        $unitsByItem = ItemUnit::whereIn('item_id', $pricedLines->keys()->all())
            ->get()
            ->groupBy('item_id');

        foreach ($pricedLines as $itemId => $lines) {
            $units = $unitsByItem->get($itemId, collect());
            $factors = $units->mapWithKeys(fn (ItemUnit $unit) => [
                $unit->id => (float) ($unit->conversion_factor > 0 ? $unit->conversion_factor : 1.0),
            ]);

            $enteredCosts = $lines
                ->unique(fn (array $line) => (int) $line['item_unit_id'])
                ->mapWithKeys(fn (array $line) => [(int) $line['item_unit_id'] => (float) $line['unit_cost']]);

            $referenceUnitId = $enteredCosts->keys()
                ->sortByDesc(fn (int $unitId) => $factors->get($unitId, 1.0))
                ->first();
            $baseCost = $enteredCosts->get($referenceUnitId) / $factors->get($referenceUnitId, 1.0);

            foreach ($units as $unit) {
                if ((float) $unit->cost != 0) {
                    continue;
                }

                $unit->update([
                    'cost' => $enteredCosts->get($unit->id, round($baseCost * $factors->get($unit->id), 4)),
                ]);
            }
        }
    }

    /**
     * تحديث أو دمج أسطر صنف غير خاضع للتشغيلات داخل مسودة أول المدة
     */
    private function upsertStandardDraftLines(
        OpeningStock $draft,
        Item $item,
        array $lines,
        $unitsById,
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

            $qty = (float) $line['quantity'];
            $cost = (float) $line['unit_cost'];
            $unitId = $itemUnit->id;

            if (!isset($grouped[$unitId])) {
                $grouped[$unitId] = ['qty' => 0.0, 'value' => 0.0];
            }
            $grouped[$unitId]['qty'] += $qty;
            $grouped[$unitId]['value'] += $qty * $cost;
        }

        foreach ($grouped as $unitId => $agg) {
            $existing = $mode === 'add'
                ? $draft->items()->where('item_id', $item->id)->where('item_unit_id', $unitId)->first()
                : null;

            if ($existing) {
                $newQty = round((float) $existing->quantity + $agg['qty'], 4);
                $newValue = ((float) $existing->quantity * (float) $existing->unit_cost) + $agg['value'];
                $newCost = $newQty > 0 ? round($newValue / $newQty, 2) : 0.0;

                $existing->update([
                    'quantity'  => $newQty,
                    'unit_cost' => $newCost,
                    'subtotal'  => round($newQty * $newCost, 2),
                ]);
            } else {
                $qty = round($agg['qty'], 4);
                $cost = $qty > 0 ? round($agg['value'] / $qty, 2) : 0.0;

                $draft->items()->create([
                    'item_id'      => $item->id,
                    'item_unit_id' => $unitId,
                    'quantity'     => $qty,
                    'unit_cost'    => $cost,
                    'subtotal'     => round($qty * $cost, 2),
                ]);
            }
        }
    }

    /**
     * تحديث أو دمج أسطر صنف خاضع للتشغيلات داخل مسودة أول المدة
     */
    private function upsertBatchDraftLines(
        OpeningStock $draft,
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

            $rawBatch = trim((string) ($line['batch_number'] ?? ''));
            if ($rawBatch === '') {
                throw new Exception("رقم التشغيلة إلزامي للصنف [{$item->name}].");
            }
            if (empty($line['expiry_date'])) {
                throw new Exception("تاريخ الصلاحية إلزامي للصنف [{$item->name}].");
            }

            $normalizedBatch = ItemBatch::normalizeBatchNumber($rawBatch);
            $expiryStr = Carbon::parse($line['expiry_date'])->format('Y-m-d');
            $signature = "{$normalizedBatch}|{$expiryStr}";

            $qty = (float) $line['quantity'];
            $cost = (float) $line['unit_cost'];
            $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);

            if (!isset($grouped[$signature])) {
                $grouped[$signature] = [
                    'batch_number' => $normalizedBatch,
                    'expiry_date'  => $expiryStr,
                    'entries'      => [],
                ];
            }
            $grouped[$signature]['entries'][] = [
                'item_unit_id' => $itemUnit->id,
                'factor'       => $factor,
                'qty'          => $qty,
                'cost'         => $cost,
            ];
        }

        foreach ($grouped as $data) {
            $existing = $mode === 'add'
                ? $draft->items()
                    ->where('item_id', $item->id)
                    ->where('batch_number', $data['batch_number'])
                    ->whereDate('expiry_date', $data['expiry_date'])
                    ->first()
                : null;

            $entries = $data['entries'];
            $distinctUnitIds = collect($entries)->pluck('item_unit_id')->unique()->values();
            $useSingleUnit = !$existing && $distinctUnitIds->count() === 1;

            if ($existing) {
                $existingUnit = $unitsById->get($existing->item_unit_id) ?? $baseItemUnit;
                $existingFactor = (float) ($existingUnit->conversion_factor > 0 ? $existingUnit->conversion_factor : 1.0);
                $sameUnit = $distinctUnitIds->count() === 1 && (int) $distinctUnitIds->first() === (int) $existing->item_unit_id;

                if ($sameUnit) {
                    $addedQty = collect($entries)->sum('qty');
                    $addedValue = collect($entries)->sum(fn ($e) => $e['qty'] * $e['cost']);
                    $newQty = round((float) $existing->quantity + $addedQty, 4);
                    $newValue = ((float) $existing->quantity * (float) $existing->unit_cost) + $addedValue;
                    $newCost = $newQty > 0 ? round($newValue / $newQty, 2) : 0.0;

                    $existing->update([
                        'quantity'  => $newQty,
                        'unit_cost' => $newCost,
                        'subtotal'  => round($newQty * $newCost, 2),
                    ]);
                } else {
                    $totalBaseQty = ((float) $existing->quantity * $existingFactor)
                        + collect($entries)->sum(fn ($e) => $e['qty'] * $e['factor']);
                    $totalValue = ((float) $existing->quantity * (float) $existing->unit_cost)
                        + collect($entries)->sum(fn ($e) => $e['qty'] * $e['cost']);
                    $newBaseQty = round($totalBaseQty, 4);
                    $newBaseCost = $newBaseQty > 0 ? round($totalValue / $newBaseQty, 2) : 0.0;

                    $existing->update([
                        'item_unit_id' => $baseItemUnit->id,
                        'quantity'     => $newBaseQty,
                        'unit_cost'    => $newBaseCost,
                        'subtotal'     => round($newBaseQty * $newBaseCost, 2),
                    ]);
                }
            } elseif ($useSingleUnit) {
                $totalQty = round(collect($entries)->sum('qty'), 4);
                $totalValue = collect($entries)->sum(fn ($e) => $e['qty'] * $e['cost']);
                $cost = $totalQty > 0 ? round($totalValue / $totalQty, 2) : 0.0;

                $draft->items()->create([
                    'item_id'      => $item->id,
                    'item_unit_id' => (int) $distinctUnitIds->first(),
                    'batch_number' => $data['batch_number'],
                    'expiry_date'  => $data['expiry_date'],
                    'quantity'     => $totalQty,
                    'unit_cost'    => $cost,
                    'subtotal'     => round($totalQty * $cost, 2),
                ]);
            } else {
                $totalBaseQty = round(collect($entries)->sum(fn ($e) => $e['qty'] * $e['factor']), 4);
                $totalValue = collect($entries)->sum(fn ($e) => $e['qty'] * $e['cost']);
                $baseCost = $totalBaseQty > 0 ? round($totalValue / $totalBaseQty, 2) : 0.0;

                $draft->items()->create([
                    'item_id'      => $item->id,
                    'item_unit_id' => $baseItemUnit->id,
                    'batch_number' => $data['batch_number'],
                    'expiry_date'  => $data['expiry_date'],
                    'quantity'     => $totalBaseQty,
                    'unit_cost'    => $baseCost,
                    'subtotal'     => round($totalBaseQty * $baseCost, 2),
                ]);
            }
        }
    }

    /**
     * التحقق من أن الصنف مخزني وقابل للجرد (استبعاد الخدمات والأصناف التجميعية)
     */
    private function assertItemIsStockable(Item $item): void
    {
        if ($item->item_type === 'service' || $item->is_composite) {
            throw new Exception("لا يمكن جرد أو إدخال رصيد افتتاحي للصنف [{$item->name}] لأنه خدمة أو صنف تجميعي غير مخزني.");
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
     * محرك صياغة وتوجيه قيد بضاعة أول المدة المتوازن
     */
    private function generateOpeningStockJournal(OpeningStock $openingStock, float $totalValue, int $userId): JournalEntry
    {
        if ($totalValue <= 0) {
            throw new Exception('فشل التوجيه المحاسبي: لا يمكن توليد قيد مالي لمستند قيمته الإجمالية صفر.');
        }

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $assetCapitalAccount = Account::where('code', '2202')->firstOrFail();

        // طرفا القيد يُنسبان لمركز تكلفة المخزن (إن وُجد) حتى يبقى القيد متوازناً داخل المركز نفسه
        $costCenterId = Store::whereKey($openingStock->store_id)->value('cost_center_id');

        $lines = [
            [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $costCenterId,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $openingStock->store_id,
                'debit'           => $totalValue,
                'credit'          => 0.00,
                'line_notes'      => 'قيد مدين لإثبات قيمة بضاعة أول المدة الواردة للمستودع بموجب مستند: ' . $openingStock->opening_number,
            ],
            [
                'account_id'     => $assetCapitalAccount->id,
                'cost_center_id' => $costCenterId,
                'debit'          => 0.00,
                'credit'         => $totalValue,
                'line_notes'     => 'قيد دائن لحساب رأس مال الأصول المخزنية التأسيسية بموجب مستند: ' . $openingStock->opening_number,
            ]
        ];

        return $this->journalService->createEntry([
            'entry_number' => $openingStock->opening_number,
            'entry_date'   => Carbon::parse($openingStock->opening_date)->format('Y-m-d'),
            'type'         => JournalEntry::TYPE_OPENING_BALANCE,
            'notes'        => $openingStock->notes ?? 'قيد تأسيسي تلقائي متوازن ناتج عن مستند بضاعة أول المدة',
            'user_id'      => $userId,
            'lines'        => $lines
        ]);
    }
}
