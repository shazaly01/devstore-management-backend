<?php

namespace App\Services;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemMovement;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferItemBatch;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockTransferService
{
    private const EPSILON = 0.0001;

    protected StockMovementService $stockMovementService;
    protected JournalEntryService $journalEntryService;
    protected LicenseService $licenseService;
    protected BatchStockService $batchService;
    protected SequenceService $sequenceService;

    public function __construct(
        StockMovementService $stockMovementService,
        JournalEntryService $journalEntryService,
        LicenseService $licenseService,
        BatchStockService $batchService,
        SequenceService $sequenceService
    ) {
        $this->stockMovementService = $stockMovementService;
        $this->journalEntryService = $journalEntryService;
        $this->licenseService = $licenseService;
        $this->batchService = $batchService;
        $this->sequenceService = $sequenceService;
    }

    /**
     * إنشاء سند تحويل بين مخزنين (مسودة بدون أثر أو مؤكد مع تنفيذ الحركات والقيد فوراً)
     */
    public function createTransfer(array $data, int $userId): StockTransfer
    {
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($data, $userId) {
            $status = $data['status'] ?? StockTransfer::STATUS_CONFIRMED;
            $isConfirmed = $status === StockTransfer::STATUS_CONFIRMED;

            [$fromStore, $toStore] = $this->lockAndValidateStores(
                (int) $data['from_store_id'],
                (int) $data['to_store_id'],
                true
            );

            if ($isConfirmed) {
                $this->validateStoreCostCentersForPosting($fromStore, $toStore);
            }

            $transferNumber = $this->sequenceService->generateNumber(
                Sequence::MODEL_STOCK_TRANSFER,
                $fromStore->cost_center_id,
                $data['transfer_date']
            );

            $transfer = StockTransfer::create([
                'transfer_number'     => $transferNumber,
                'transfer_date'       => Carbon::parse($data['transfer_date'])->toDateString(),
                'from_store_id'       => $fromStore->id,
                'to_store_id'         => $toStore->id,
                'from_cost_center_id' => $fromStore->cost_center_id,
                'to_cost_center_id'   => $toStore->cost_center_id,
                'status'              => $status,
                'total_cost'          => 0.00,
                'notes'               => $data['notes'] ?? null,
                'user_id'             => $userId,
                'confirmed_by'        => $isConfirmed ? $userId : null,
                'confirmed_at'        => $isConfirmed ? now() : null,
            ]);

            $this->persistTransferItems($transfer, $data['items']);

            if ($isConfirmed) {
                $this->applyConfirmedEffects($transfer, $fromStore, $toStore, $userId);
            }

            return $transfer->refresh()->load($this->displayRelations());
        });
    }

    /**
     * تعديل سند تحويل قائم (مسودة / ترقية مسودة إلى مؤكد / مؤكد مع عكس وإعادة بناء الحركات والقيد)
     */
    public function updateTransfer(StockTransfer $transfer, array $data, int $actorUserId): StockTransfer
    {
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($transfer, $data, $actorUserId) {
            /** @var StockTransfer $lockedTransfer */
            $lockedTransfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            $wasConfirmed = $lockedTransfer->isConfirmed();
            $targetStatus = $data['status'] ?? ($lockedTransfer->status ?? StockTransfer::STATUS_CONFIRMED);

            if ($wasConfirmed && $targetStatus === StockTransfer::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إعادة سند التحويل المؤكد والمرحّل إلى وضع المسودة.'],
                ]);
            }

            $isNowConfirmed = $targetStatus === StockTransfer::STATUS_CONFIRMED;

            $affectedBatchIds = [];
            $affectedStockPairs = [];

            // 1. في حال كان السند مؤكداً مسبقاً، نعكس حركاته وتخصيصاته وقيده القديم أولاً
            if ($wasConfirmed) {
                $affectedStockPairs = $this->collectTransferMovementPairs($lockedTransfer->transfer_number);
                $affectedBatchIds = $this->stockMovementService->clearDocumentMovements($lockedTransfer->transfer_number);
                $lockedTransfer->batchAllocations()->forceDelete();

                if ($lockedTransfer->journal_entry_id) {
                    $oldEntry = JournalEntry::find($lockedTransfer->journal_entry_id);
                    if ($oldEntry) {
                        $this->journalEntryService->deleteEntry($oldEntry);
                        $oldEntry->forceDelete();
                    }
                }
            }

            $targetFromId = (int) $data['from_store_id'];
            $targetToId = (int) $data['to_store_id'];
            $storesChanged = ($targetFromId !== (int) $lockedTransfer->from_store_id)
                || ($targetToId !== (int) $lockedTransfer->to_store_id);

            [$fromStore, $toStore] = $this->lockAndValidateStores(
                $targetFromId,
                $targetToId,
                !$wasConfirmed || $storesChanged
            );

            if ($isNowConfirmed) {
                $this->validateStoreCostCentersForPosting($fromStore, $toStore);
            }

            // 2. تحديث الرأس وإعادة بناء السطور
            $updatePayload = [
                'transfer_date'       => Carbon::parse($data['transfer_date'])->toDateString(),
                'from_store_id'       => $fromStore->id,
                'to_store_id'         => $toStore->id,
                'from_cost_center_id' => $fromStore->cost_center_id,
                'to_cost_center_id'   => $toStore->cost_center_id,
                'status'              => $targetStatus,
                'total_cost'          => 0.00,
                'notes'               => $data['notes'] ?? null,
            ];

            if ($wasConfirmed) {
                $updatePayload['journal_entry_id'] = null;
            }

            if (!$wasConfirmed && $isNowConfirmed) {
                $updatePayload['confirmed_by'] = $actorUserId;
                $updatePayload['confirmed_at'] = now();
            }

            $lockedTransfer->update($updatePayload);
            $lockedTransfer->items()->delete();

            $this->persistTransferItems($lockedTransfer, $data['items']);

            // 3. إعادة تطبيق الأثر المخزني والمالي عند التأكيد والتحقق من عدم سالبية أي رصيد متأثر
            if ($isNowConfirmed) {
                $newlyTouchedBatchIds = $this->applyConfirmedEffects($lockedTransfer, $fromStore, $toStore, $actorUserId);

                $this->batchService->assertBatchesNonNegative(
                    array_merge($affectedBatchIds, $newlyTouchedBatchIds)
                );
                $this->assertStocksNonNegative($affectedStockPairs);
            }

            return $lockedTransfer->refresh()->load($this->displayRelations());
        });
    }

    /**
     * اعتماد وترحيل مسودة تحويل مخزني إلى سند مؤكد مع قفل الصف لمنع الترحيل المزدوج
     */
    public function confirmTransfer(StockTransfer $transfer, int $actorUserId): StockTransfer
    {
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($transfer, $actorUserId) {
            /** @var StockTransfer $lockedTransfer */
            $lockedTransfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if (!$lockedTransfer->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => ['هذا السند مؤكد ومرحّل مسبقاً.'],
                ]);
            }

            [$fromStore, $toStore] = $this->lockAndValidateStores(
                (int) $lockedTransfer->from_store_id,
                (int) $lockedTransfer->to_store_id,
                true
            );

            $this->validateStoreCostCentersForPosting($fromStore, $toStore);

            // تحديث لقطتي مراكز التكلفة بأحدث ربط على بطاقة المخزنين وقت الاعتماد
            $lockedTransfer->update([
                'from_cost_center_id' => $fromStore->cost_center_id,
                'to_cost_center_id'   => $toStore->cost_center_id,
                'status'              => StockTransfer::STATUS_CONFIRMED,
                'confirmed_by'        => $actorUserId,
                'confirmed_at'        => now(),
            ]);

            $this->applyConfirmedEffects($lockedTransfer, $fromStore, $toStore, $actorUserId);

            return $lockedTransfer->refresh()->load($this->displayRelations());
        });
    }

    /**
     * حذف سند تحويل مخزني ناعماً مع عكس كامل أثره المخزني والمالي (إن كان مؤكداً)
     */
    public function deleteTransfer(StockTransfer $transfer): void
    {
        $this->licenseService->ensureActiveLicense();

        DB::transaction(function () use ($transfer) {
            /** @var StockTransfer $lockedTransfer */
            $lockedTransfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($lockedTransfer->isConfirmed()) {
                // منع الحذف إذا كانت البضاعة المنقولة للمخزن المستلم قد استُهلكت أو بيعت بالفعل
                $this->batchService->assertDocumentBatchesCanReverse($lockedTransfer->transfer_number);
                $this->assertDocumentStocksCanReverse($lockedTransfer->transfer_number);

                $this->stockMovementService->clearDocumentMovements($lockedTransfer->transfer_number);
                $lockedTransfer->batchAllocations()->delete();

                if ($lockedTransfer->journal_entry_id) {
                    $oldEntry = JournalEntry::find($lockedTransfer->journal_entry_id);
                    if ($oldEntry) {
                        $this->journalEntryService->deleteEntry($oldEntry);
                    }
                }
            }

            $lockedTransfer->delete();
        });
    }

    /**
     * قفل المخزنين بترتيب تصاعدي ثابت للمعرفات لمنع الـ Deadlock عند التحويل المتزامن المعاكس
     *
     * @return array{0: Store, 1: Store}
     */
    protected function lockAndValidateStores(int $fromStoreId, int $toStoreId, bool $requireActive): array
    {
        if ($fromStoreId === $toStoreId) {
            throw ValidationException::withMessages([
                'to_store_id' => ['لا يمكن التحويل من المخزن إلى نفسه؛ يرجى اختيار مخزن وجهة مختلف.'],
            ]);
        }

        $orderedIds = [$fromStoreId, $toStoreId];
        sort($orderedIds);

        $stores = Store::whereIn('id', $orderedIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        /** @var Store|null $fromStore */
        $fromStore = $stores->get($fromStoreId);
        /** @var Store|null $toStore */
        $toStore = $stores->get($toStoreId);

        if (!$fromStore || !$toStore) {
            throw ValidationException::withMessages([
                'from_store_id' => ['تعذّر العثور على أحد المخزنين المحددين.'],
            ]);
        }

        if ($requireActive) {
            if (!$fromStore->is_active) {
                throw ValidationException::withMessages([
                    'from_store_id' => ["المخزن المُرسل ({$fromStore->name}) غير مفعل حالياً."],
                ]);
            }

            if (!$toStore->is_active) {
                throw ValidationException::withMessages([
                    'to_store_id' => ["المخزن المستلم ({$toStore->name}) غير مفعل حالياً."],
                ]);
            }
        }

        return [$fromStore, $toStore];
    }

    /**
     * التحقق من توافق مراكز التكلفة المستنتجة من بطاقة المخزنين مع إعدادات حساب المخزون 1104
     * (لا يفرض أي مركز تكلفة على العملاء القدامى طالما requires_cost_center = false)
     */
    protected function validateStoreCostCentersForPosting(Store $fromStore, Store $toStore): void
    {
        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();

        $checks = [
            ['store' => $fromStore, 'field' => 'from_store_id', 'label' => 'المُرسل'],
            ['store' => $toStore, 'field' => 'to_store_id', 'label' => 'المستلم'],
        ];

        $errors = [];

        foreach ($checks as $check) {
            /** @var Store $store */
            $store = $check['store'];
            $costCenterId = $store->cost_center_id ? (int) $store->cost_center_id : null;

            if ($inventoryAccount->requires_cost_center && $costCenterId === null) {
                $errors[$check['field']][] = "حساب المخزون ({$inventoryAccount->name}) يتطلب مركز تكلفة. يرجى ربط المخزن {$check['label']} ({$store->name}) بمركز تكلفة من شاشة المخازن أو إيقاف الإلزام على الحساب.";
                continue;
            }

            if ($costCenterId !== null) {
                $costCenter = CostCenter::find($costCenterId);
                if (!$costCenter) {
                    $errors[$check['field']][] = "مركز التكلفة المرتبط بالمخزن {$check['label']} ({$store->name}) غير موجود.";
                } elseif (!$costCenter->is_active) {
                    $errors[$check['field']][] = "مركز التكلفة المرتبط بالمخزن {$check['label']} ({$store->name}) غير مفعل حالياً.";
                } elseif ($costCenter->hasChildren()) {
                    $errors[$check['field']][] = "مركز التكلفة المرتبط بالمخزن {$check['label']} ({$store->name}) مركز رئيسي له فروع؛ يرجى ربط المخزن بمركز فرعي نهائي.";
                }
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * حفظ أسطر سند التحويل مع حساب التكلفة المرجعية الأولية (ومراعاة تعطيل الباتشات أو عدم تتبع الصنف)
     */
    protected function persistTransferItems(StockTransfer $transfer, array $items): void
    {
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $itemIds = collect($items)->pluck('item_id')->unique()->all();
        $unitIds = collect($items)->pluck('item_unit_id')->unique()->all();

        $itemsMap = Item::with(['baseUnit', 'units.unit'])->whereIn('id', $itemIds)->get()->keyBy('id');
        $unitsMap = ItemUnit::with('unit')->whereIn('id', $unitIds)->get()->keyBy('id');
        $fromStore = Store::find((int) $transfer->from_store_id);
        $toStore = Store::find((int) $transfer->to_store_id);
        $unitPolicy = app(StoreUnitPolicyService::class);

        $draftTotal = 0.00;

        foreach ($items as $line) {
            /** @var Item|null $item */
            $item = $itemsMap->get((int) $line['item_id']);
            /** @var ItemUnit|null $itemUnit */
            $itemUnit = $unitsMap->get((int) $line['item_unit_id']);

            if (!$item || !$itemUnit || (int) $itemUnit->item_id !== (int) $item->id) {
                throw ValidationException::withMessages([
                    'items' => ['بيانات الصنف أو وحدة القياس غير متطابقة.'],
                ]);
            }

            if ($item->item_type !== 'product' || (bool) $item->is_composite) {
                throw ValidationException::withMessages([
                    'items' => ["الصنف ({$item->name}) غير قابل للتحويل المخزني المباشر."],
                ]);
            }

            $quantity = (float) $line['quantity'];
            $unitFactor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
            $baseQuantity = round($quantity * $unitFactor, 4);

            if ($fromStore && $fromStore->wholesale_only) {
                $unitPolicy->assertAllowedUnitForStore($fromStore, $item, $itemUnit);
            }
            if ($toStore && $toStore->wholesale_only) {
                $unitPolicy->assertTransferQtyFitsDestination($toStore, $item, $baseQuantity);
            }

            $baseUnitCost = $this->resolveBaseUnitCost($item, $itemUnit);

            $preferredBatchId = null;
            $batchNumber = null;
            $expiryDate = null;

            if ($batchesEnabled && $item->usesBatchTracking() && !empty($line['item_batch_id'])) {
                $preferredBatch = ItemBatch::where('id', (int) $line['item_batch_id'])
                    ->where('item_id', $item->id)
                    ->where('store_id', $transfer->from_store_id)
                    ->first();

                if ($preferredBatch) {
                    $preferredBatchId = $preferredBatch->id;
                    $batchNumber = $preferredBatch->batch_number;
                    $expiryDate = $preferredBatch->expiry_date?->format('Y-m-d');
                    if ((float) $preferredBatch->unit_cost > 0) {
                        $baseUnitCost = (float) $preferredBatch->unit_cost;
                    }
                }
            }

            $unitCost = round($baseUnitCost * $unitFactor, 4);
            $lineTotalCost = round($baseQuantity * $baseUnitCost, 2);
            $draftTotal += $lineTotalCost;

            $transfer->items()->create([
                'item_id'       => $item->id,
                'item_unit_id'  => $itemUnit->id,
                'item_batch_id' => $preferredBatchId,
                'batch_number'  => $batchNumber,
                'expiry_date'   => $expiryDate,
                'quantity'      => $quantity,
                'unit_factor'   => $unitFactor,
                'base_quantity' => $baseQuantity,
                'unit_cost'     => $unitCost,
                'total_cost'    => $lineTotalCost,
            ]);
        }

        $transfer->update([
            'total_cost' => round($draftTotal, 2),
        ]);
    }

    /**
     * تنفيذ الحركات المخزنية (تحويل صادر + وارد)، نقل التشغيلات إن كانت مفعّلة، وتوليد القيد المحاسبي
     *
     * @return array<int, int> معرفات التشغيلات المتأثرة (المصدر والوجهة)
     */
    protected function applyConfirmedEffects(
        StockTransfer $transfer,
        Store $fromStore,
        Store $toStore,
        int $userId
    ): array {
        $touchedBatchIds = [];
        $totalTransferCost = 0.00;
        $refDate = Carbon::parse($transfer->transfer_date)->toDateString();
        $unitPolicy = app(StoreUnitPolicyService::class);

        $transferItems = $transfer->items()
            ->with(['item.baseUnit', 'item.units.unit', 'itemUnit.unit'])
            ->get();

        foreach ($transferItems as $transferItem) {
            /** @var Item $item */
            $item = $transferItem->item;
            /** @var ItemUnit $itemUnit */
            $itemUnit = $transferItem->itemUnit;

            $quantity = (float) $transferItem->quantity;
            $unitFactor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
            $baseQuantity = round($quantity * $unitFactor, 4);
            $unitName = $itemUnit->unit?->name ?? 'حبة';
            $baseUnitName = $item->baseUnit?->name ?? $unitName;
            $fallbackBaseCost = $this->resolveBaseUnitCost($item, $itemUnit);

            if ($fromStore->wholesale_only) {
                $unitPolicy->assertAllowedUnitForStore($fromStore, $item, $itemUnit);
            }
            if ($toStore->wholesale_only) {
                $unitPolicy->assertTransferQtyFitsDestination($toStore, $item, $baseQuantity);
            }

            if ($item->usesBatchTracking()) {
                // 1. الأصناف الخاضعة لنظام التشغيلات وتواريخ الصلاحية (يدوي أو FEFO)
                $allocations = $this->batchService->allocateForTransfer(
                    (int) $item->id,
                    (int) $fromStore->id,
                    $baseQuantity,
                    $transferItem->item_batch_id ? (int) $transferItem->item_batch_id : null,
                    $refDate
                );

                $lineTotalCost = 0.00;

                foreach ($allocations as $alloc) {
                    /** @var ItemBatch $fromBatch */
                    $fromBatch = $alloc['batch'];
                    $takeBaseQty = (float) $alloc['base_quantity'];
                    $batchBaseCost = (float) $fromBatch->unit_cost > 0
                        ? (float) $fromBatch->unit_cost
                        : $fallbackBaseCost;

                    $expiryStr = $fromBatch->expiry_date->toDateString();

                    // إنشاء أو دمج التشغيلة المطابقة في المخزن المستلم بنفس رقم الباتش وتاريخ الصلاحية والتكلفة والمورد
                    $toBatch = $this->batchService->findOrCreateBatch(
                        (int) $item->id,
                        (int) $toStore->id,
                        $fromBatch->batch_number,
                        $expiryStr,
                        $batchBaseCost,
                        $fromBatch->supplier_id ? (int) $fromBatch->supplier_id : null
                    );

                    // الحفاظ على حالة إيقاف التشغيلة عند نقل تشغيلة موقوفة يدوياً لمخزن آخر لأول مرة
                    if (!$fromBatch->is_active && $toBatch->wasRecentlyCreated) {
                        $toBatch->update(['is_active' => false]);
                    }

                    $touchedBatchIds[] = (int) $fromBatch->id;
                    $touchedBatchIds[] = (int) $toBatch->id;

                    // ضمان عدم نشوء فروقات كسرية عند تقسيم الوحدة الكبرى على أكثر من تشغيلة
                    $displayQty = round($takeBaseQty / $unitFactor, 4);
                    $reconstructed = round($displayQty * $unitFactor, 4);

                    if (abs($reconstructed - $takeBaseQty) <= 0.00001) {
                        $movQty = $displayQty;
                        $movFactor = $unitFactor;
                        $movUnitName = $unitName;
                        $movCostPrice = round($batchBaseCost * $unitFactor, 2);
                    } else {
                        $movQty = $takeBaseQty;
                        $movFactor = 1.0;
                        $movUnitName = $baseUnitName;
                        $movCostPrice = round($batchBaseCost, 2);
                    }

                    // حركة الصادر من المخزن المُرسل
                    $this->stockMovementService->recordMovement(
                        (int) $item->id,
                        (int) $fromStore->id,
                        (int) $itemUnit->id,
                        'transfer_out',
                        $transfer->transfer_number,
                        $movUnitName,
                        -$movQty,
                        $movFactor,
                        $movCostPrice,
                        "تحويل صادر إلى مخزن ({$toStore->name}) - سند رقم: {$transfer->transfer_number}",
                        $userId,
                        (int) $fromBatch->id
                    );

                    // حركة الوارد إلى المخزن المستلم
                    $this->stockMovementService->recordMovement(
                        (int) $item->id,
                        (int) $toStore->id,
                        (int) $itemUnit->id,
                        'transfer_in',
                        $transfer->transfer_number,
                        $movUnitName,
                        $movQty,
                        $movFactor,
                        $movCostPrice,
                        "تحويل وارد من مخزن ({$fromStore->name}) - سند رقم: {$transfer->transfer_number}",
                        $userId,
                        (int) $toBatch->id
                    );

                    StockTransferItemBatch::create([
                        'stock_transfer_id'      => $transfer->id,
                        'stock_transfer_item_id' => $transferItem->id,
                        'from_item_batch_id'     => $fromBatch->id,
                        'to_item_batch_id'       => $toBatch->id,
                        'batch_number'           => $fromBatch->batch_number,
                        'expiry_date'            => $expiryStr,
                        'quantity'               => $displayQty,
                        'unit_factor'            => $unitFactor,
                        'base_quantity'          => $takeBaseQty,
                        'unit_cost'              => round($batchBaseCost, 4),
                    ]);

                    $lineTotalCost += ($takeBaseQty * $batchBaseCost);
                }

                $lineTotalCost = round($lineTotalCost, 2);
                $effectiveUnitCost = $quantity > 0 ? round($lineTotalCost / $quantity, 4) : 0.0000;
                $firstAllocBatch = $allocations[0]['batch'] ?? null;

                $transferItem->update([
                    'batch_number' => $transferItem->batch_number ?? $firstAllocBatch?->batch_number,
                    'expiry_date'  => $transferItem->expiry_date ?? $firstAllocBatch?->expiry_date?->format('Y-m-d'),
                    'unit_cost'    => $effectiveUnitCost,
                    'total_cost'   => $lineTotalCost,
                ]);

                $totalTransferCost += $lineTotalCost;
            } else {
                // 2. الأصناف العادية (أو عندما يكون نظام التشغيلات معطّلاً من الضبط)
                $this->lockStoreStockPair((int) $item->id, (int) $fromStore->id, (int) $toStore->id);

                $sourceStock = ItemStock::where('item_id', $item->id)
                    ->where('store_id', $fromStore->id)
                    ->lockForUpdate()
                    ->first();

                $availableBase = $sourceStock ? (float) $sourceStock->current_quantity : 0.0000;
                if (($availableBase + self::EPSILON) < $baseQuantity) {
                    $availText = $fromStore->wholesale_only
                        ? $unitPolicy->formatErrorStockLabel($fromStore, $item, $availableBase)
                        : "{$availableBase} بالوحدة الأساسية";
                    $reqText = $fromStore->wholesale_only
                        ? $unitPolicy->formatErrorStockLabel($fromStore, $item, $baseQuantity)
                        : "{$baseQuantity}";

                    throw ValidationException::withMessages([
                        'items' => [
                            "عفواً، الرصيد المتوفر للصنف [{$item->name}] في المخزن المُرسل ({$fromStore->name}) هو ({$availText}) فقط، والكمية المطلوبة للتحويل ({$reqText})."
                        ],
                    ]);
                }

                $lineUnitCost = round($fallbackBaseCost * $unitFactor, 4);
                $lineTotalCost = round($baseQuantity * $fallbackBaseCost, 2);
                $movCostPrice = round($lineUnitCost, 2);

                // حركة الصادر من المخزن المُرسل
                $this->stockMovementService->recordMovement(
                    (int) $item->id,
                    (int) $fromStore->id,
                    (int) $itemUnit->id,
                    'transfer_out',
                    $transfer->transfer_number,
                    $unitName,
                    -$quantity,
                    $unitFactor,
                    $movCostPrice,
                    "تحويل صادر إلى مخزن ({$toStore->name}) - سند رقم: {$transfer->transfer_number}",
                    $userId,
                    null
                );

                // حركة الوارد إلى المخزن المستلم
                $this->stockMovementService->recordMovement(
                    (int) $item->id,
                    (int) $toStore->id,
                    (int) $itemUnit->id,
                    'transfer_in',
                    $transfer->transfer_number,
                    $unitName,
                    $quantity,
                    $unitFactor,
                    $movCostPrice,
                    "تحويل وارد من مخزن ({$fromStore->name}) - سند رقم: {$transfer->transfer_number}",
                    $userId,
                    null
                );

                $transferItem->update([
                    'unit_cost'  => $lineUnitCost,
                    'total_cost' => $lineTotalCost,
                ]);

                $totalTransferCost += $lineTotalCost;
            }
        }

        $totalTransferCost = round($totalTransferCost, 2);
        $transfer->update(['total_cost' => $totalTransferCost]);

        $journalEntry = $this->generateJournalEntry($transfer, $fromStore, $toStore, $totalTransferCost, $userId);
        if ($journalEntry) {
            $transfer->update(['journal_entry_id' => $journalEntry->id]);
        }

        return array_values(array_unique($touchedBatchIds));
    }

    /**
     * توليد القيد المحاسبي المزدوج لتحويل المخزون بالتكلفة على الحساب الموحد 1104 مع استنتاج مراكز التكلفة تلقائياً
     */
    protected function generateJournalEntry(
        StockTransfer $transfer,
        Store $fromStore,
        Store $toStore,
        float $totalCost,
        int $userId
    ): ?JournalEntry {
        if ($totalCost <= 0) {
            return null;
        }

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();

        $lines = [
            // الطرف المدين: زيادة قيمة المخزون في المخزن المستلم (مع مركز تكلفته إن وُجد)
            [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $toStore->cost_center_id,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $toStore->id,
                'debit'           => $totalCost,
                'credit'          => 0.00,
                'line_notes'      => "تحويل مخزني وارد من ({$fromStore->name}) - سند رقم: {$transfer->transfer_number}",
            ],
            // الطرف الدائن: تخفيض قيمة المخزون في المخزن المُرسل (مع مركز تكلفته إن وُجد)
            [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $fromStore->cost_center_id,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $fromStore->id,
                'debit'           => 0.00,
                'credit'          => $totalCost,
                'line_notes'      => "تحويل مخزني صادر إلى ({$toStore->name}) - سند رقم: {$transfer->transfer_number}",
            ],
        ];

        return $this->journalEntryService->createEntry([
            'entry_number' => $transfer->transfer_number,
            'entry_date'   => Carbon::parse($transfer->transfer_date)->format('Y-m-d'),
            'type'         => JournalEntry::TYPE_JOURNAL,
            'notes'        => $transfer->notes ?? "قيد تحويل مخزني تلقائي من ({$fromStore->name}) إلى ({$toStore->name})",
            'user_id'      => $userId,
            'lines'        => $lines,
        ]);
    }

    /**
     * قفل سطري رصيد الصنف في المخزنين بترتيب تصاعدي لمعرف المخزن لتفادي الـ Deadlock
     */
    protected function lockStoreStockPair(int $itemId, int $storeA, int $storeB): void
    {
        $orderedStoreIds = [$storeA, $storeB];
        sort($orderedStoreIds);

        ItemStock::where('item_id', $itemId)
            ->whereIn('store_id', $orderedStoreIds)
            ->orderBy('store_id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * التحقق قبل حذف سند تحويل مؤكد من أن رصيد المخزن المستلم لم يُستهلك أو يُبع منه بعد التحويل
     */
    protected function assertDocumentStocksCanReverse(string $documentNo): void
    {
        $inboundMovements = ItemMovement::where('document_no', $documentNo)
            ->where('movement_type', 'transfer_in')
            ->get();

        $netAddedByPair = [];
        foreach ($inboundMovements as $movement) {
            $key = "{$movement->item_id}:{$movement->store_id}";
            if (!isset($netAddedByPair[$key])) {
                $netAddedByPair[$key] = [
                    'item_id'  => (int) $movement->item_id,
                    'store_id' => (int) $movement->store_id,
                    'qty'      => 0.0,
                ];
            }
            $netAddedByPair[$key]['qty'] += (float) $movement->base_quantity;
        }

        foreach ($netAddedByPair as $entry) {
            if ($entry['qty'] <= self::EPSILON) {
                continue;
            }

            $stock = ItemStock::where('item_id', $entry['item_id'])
                ->where('store_id', $entry['store_id'])
                ->lockForUpdate()
                ->first();

            $currentQty = $stock ? (float) $stock->current_quantity : 0.0;
            if (($currentQty - $entry['qty']) < -self::EPSILON) {
                $itemName = Item::whereKey($entry['item_id'])->value('name') ?? "صنف #{$entry['item_id']}";
                $storeName = Store::whereKey($entry['store_id'])->value('name') ?? "مخزن #{$entry['store_id']}";
                throw ValidationException::withMessages([
                    'document' => [
                        "لا يمكن حذف أو إلغاء سند التحويل ({$documentNo}) لأنه تم بيع أو صرف كميات من الصنف [{$itemName}] في المخزن المستلم ({$storeName}) بعد التحويل."
                    ],
                ]);
            }
        }
    }

    /**
     * جمع أزواج (الصنف، المخزن) المتأثرة بحركات المستند قبل عكسها تمهيداً للتحقق المؤجل بعد التعديل
     *
     * @return array<int, array{item_id: int, store_id: int}>
     */
    protected function collectTransferMovementPairs(string $documentNo): array
    {
        $rows = ItemMovement::where('document_no', $documentNo)
            ->select(['item_id', 'store_id'])
            ->distinct()
            ->get();

        return $rows->map(fn ($row) => [
            'item_id'  => (int) $row->item_id,
            'store_id' => (int) $row->store_id,
        ])->all();
    }

    /**
     * التحقق المؤجل بعد تعديل سند مؤكد من عدم وجود أي رصيد مخزني سالب في المخزنين
     *
     * @param  array<int, array{item_id: int, store_id: int}>  $pairs
     */
    protected function assertStocksNonNegative(array $pairs): void
    {
        foreach ($pairs as $pair) {
            $stock = ItemStock::where('item_id', $pair['item_id'])
                ->where('store_id', $pair['store_id'])
                ->lockForUpdate()
                ->first();

            if ($stock && (float) $stock->current_quantity < -self::EPSILON) {
                $itemName = Item::whereKey($pair['item_id'])->value('name') ?? "صنف #{$pair['item_id']}";
                $storeName = Store::whereKey($pair['store_id'])->value('name') ?? "مخزن #{$pair['store_id']}";
                throw ValidationException::withMessages([
                    'items' => [
                        "لا يمكن حفظ التعديل لأن رصيد الصنف [{$itemName}] في المخزن ({$storeName}) سيصبح سالباً ({$stock->current_quantity}) نتيجة حركات لاحقة."
                    ],
                ]);
            }
        }
    }

    /**
     * حساب تكلفة الوحدة الأساسية للصنف (مع تراجع آمن إلى تكلفة الوحدة المختارة ÷ معامل التحويل)
     */
    protected function resolveBaseUnitCost(Item $item, ItemUnit $itemUnit): float
    {
        $baseUnitRow = $item->relationLoaded('units')
            ? $item->units->firstWhere('unit_id', $item->base_unit_id)
            : ItemUnit::where('item_id', $item->id)->where('unit_id', $item->base_unit_id)->first();

        if ($baseUnitRow && (float) $baseUnitRow->cost > 0) {
            return (float) $baseUnitRow->cost;
        }

        $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
        if ((float) $itemUnit->cost > 0) {
            return round((float) $itemUnit->cost / $factor, 4);
        }

        return 0.0000;
    }

    /**
     * العلاقات القياسية المحمّلة لعرض سند التحويل (مع عزل علاقات الباتش عند تعطيله من الضبط)
     *
     * @return array<int, string>
     */
    public function displayRelations(): array
    {
        $relations = [
            'fromStore',
            'toStore',
            'fromCostCenter',
            'toCostCenter',
            'user',
            'confirmer',
            'journalEntry',
            'items.stockTransfer',
            'items.item.stocks',
            'items.item.units.unit',
            'items.itemUnit.unit',
        ];

        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
            $relations[] = 'items.batchAllocations';
        }

        return $relations;
    }

    // =========================================================================
    // --- منطق نطاق الصلاحية للمستخدم (المخزن ومركز التكلفة) وتأكيد الاستلام ---
    // =========================================================================

    /**
     * تحليل نطاق العزل للمستخدم الحالي:
     * - غير مقيّد (مدير عام / عميل قديم): is_unscoped = true
     * - مقيّد بمخزن محدد (users.store_id): الأولوية للمخزن المحدد
     * - مقيّد بمركز تكلفة فقط (users.cost_center_id): يشمل المركز وفروعه الأبناء
     *
     * @return array{is_unscoped: bool, store_id: int|null, cost_center_ids: array<int, int>}
     */
    public function resolveUserTransferScope(?User $user): array
    {
        if (!$user) {
            return [
                'is_unscoped'     => false,
                'store_id'        => null,
                'cost_center_ids' => [],
            ];
        }

        $scopedStoreId = $user->scopedStoreId();
        if ($scopedStoreId !== null) {
            return [
                'is_unscoped'     => false,
                'store_id'        => $scopedStoreId,
                'cost_center_ids' => [],
            ];
        }

        $scopedCostCenterId = $user->scopedCostCenterId();
        if ($scopedCostCenterId !== null) {
            $cc = CostCenter::find($scopedCostCenterId);
            $ccIds = $cc ? $cc->getSelfAndDescendantIds() : [$scopedCostCenterId];

            return [
                'is_unscoped'     => false,
                'store_id'        => null,
                'cost_center_ids' => $ccIds,
            ];
        }

        return [
            'is_unscoped'     => true,
            'store_id'        => null,
            'cost_center_ids' => [],
        ];
    }

    /**
     * التحقق مما إذا كان المخزن يقع ضمن نطاق ملكية المستخدم (مخزنه أو ضمن مركز تكلفته)
     */
    public function userOwnsStore(?User $user, Store $store): bool
    {
        $scope = $this->resolveUserTransferScope($user);
        if ($scope['is_unscoped']) {
            return true;
        }

        if ($scope['store_id'] !== null) {
            return (int) $store->id === $scope['store_id'];
        }

        return $store->cost_center_id !== null
            && in_array((int) $store->cost_center_id, $scope['cost_center_ids'], true);
    }

    /**
     * التحقق مما إذا كان المستخدم يمثل طرف الإرسال (المصدر) في هذا السند
     */
    public function userOwnsTransferSource(?User $user, StockTransfer $transfer): bool
    {
        $scope = $this->resolveUserTransferScope($user);
        if ($scope['is_unscoped']) {
            return true;
        }

        if ($scope['store_id'] !== null) {
            return (int) $transfer->from_store_id === $scope['store_id'];
        }

        $sourceCcId = $transfer->from_cost_center_id
            ?? ($transfer->relationLoaded('fromStore') ? $transfer->fromStore?->cost_center_id : null);

        return $sourceCcId !== null && in_array((int) $sourceCcId, $scope['cost_center_ids'], true);
    }

    /**
     * التحقق مما إذا كان المستخدم يمثل طرف الاستلام (الوجهة) في هذا السند
     */
    public function userOwnsTransferDestination(?User $user, StockTransfer $transfer): bool
    {
        $scope = $this->resolveUserTransferScope($user);
        if ($scope['is_unscoped']) {
            return true;
        }

        if ($scope['store_id'] !== null) {
            return (int) $transfer->to_store_id === $scope['store_id'];
        }

        $destCcId = $transfer->to_cost_center_id
            ?? ($transfer->relationLoaded('toStore') ? $transfer->toStore?->cost_center_id : null);

        return $destCcId !== null && in_array((int) $destCcId, $scope['cost_center_ids'], true);
    }

    /**
     * التحقق من حق المستخدم في استعراض السند (صادر من نطاقه أو وارد إليه أو مدير غير مقيّد)
     */
    public function userCanViewTransfer(?User $user, StockTransfer $transfer): bool
    {
        $scope = $this->resolveUserTransferScope($user);
        if ($scope['is_unscoped']) {
            return true;
        }

        return $this->userOwnsTransferSource($user, $transfer)
            || $this->userOwnsTransferDestination($user, $transfer);
    }

    /**
     * التحقق من حق المستخدم في تأكيد استلام مسودة التحويل:
     * - المدير غير المقيّد: يمكنه اعتماد أي مسودة (بصلاحية confirm).
     * - المستخدم المقيّد بمخزن أو مركز تكلفة: يؤكد استلام السندات الواردة إلى مخزنه/مركزه فقط.
     */
    public function userCanConfirmTransfer(?User $user, StockTransfer $transfer): bool
    {
        if (!$user || !$transfer->isDraft() || !$user->can('confirm', $transfer)) {
            return false;
        }

        return $this->userOwnsTransferDestination($user, $transfer);
    }

    /**
     * التحقق من حق المستخدم في تعديل السند:
     * - السند المؤكد مقفل نهائياً على المستخدمين المقيّدين بمخزن أو مركز تكلفة (يعالج الخطأ بتحويل عكسي أو جديد).
     * - المدير غير المقيّد يحتفظ بإمكانية التعديل عبر صلاحية Policy.
     */
    public function userCanEditTransfer(?User $user, StockTransfer $transfer): bool
    {
        if (!$user || !$user->can('update', $transfer)) {
            return false;
        }

        $scope = $this->resolveUserTransferScope($user);
        if (!$scope['is_unscoped'] && $transfer->isConfirmed()) {
            return false;
        }

        return $this->userOwnsTransferSource($user, $transfer);
    }

    /**
     * التحقق من حق المستخدم في حذف السند:
     * - السند المؤكد مقفل نهائياً على المستخدمين المقيّدين بمخزن أو مركز تكلفة.
     * - المدير غير المقيّد يحتفظ بإمكانية الحذف عبر صلاحية Policy.
     */
    public function userCanDeleteTransfer(?User $user, StockTransfer $transfer): bool
    {
        if (!$user || !$user->can('delete', $transfer)) {
            return false;
        }

        $scope = $this->resolveUserTransferScope($user);
        if (!$scope['is_unscoped'] && $transfer->isConfirmed()) {
            return false;
        }

        return $this->userOwnsTransferSource($user, $transfer);
    }

    /**
     * تطبيق نطاق العزل واتجاه العرض (all / incoming / outgoing / pending_incoming) على استعلام القائمة
     */
    public function applyScopeToQuery(Builder $query, ?User $user, ?string $direction = null): Builder
    {
        $scope = $this->resolveUserTransferScope($user);
        $dir = $direction ?: 'all';

        if ($scope['is_unscoped']) {
            if ($dir === 'pending_incoming') {
                $query->where('status', StockTransfer::STATUS_DRAFT);
            }

            return $query;
        }

        $applySourceMatch = function (Builder $q) use ($scope): void {
            if ($scope['store_id'] !== null) {
                $q->where('from_store_id', $scope['store_id']);
            } else {
                $q->whereIn('from_cost_center_id', $scope['cost_center_ids']);
            }
        };

        $applyDestMatch = function (Builder $q) use ($scope): void {
            if ($scope['store_id'] !== null) {
                $q->where('to_store_id', $scope['store_id']);
            } else {
                $q->whereIn('to_cost_center_id', $scope['cost_center_ids']);
            }
        };

        if ($dir === 'outgoing') {
            $applySourceMatch($query);
            return $query;
        }

        if ($dir === 'incoming') {
            $applyDestMatch($query);
            return $query;
        }

        if ($dir === 'pending_incoming') {
            $query->where('status', StockTransfer::STATUS_DRAFT);
            $applyDestMatch($query);
            return $query;
        }

        // الافتراضي: عرض الصادر والوارد الخاص بنطاق المستخدم
        $query->where(function (Builder $outer) use ($applySourceMatch, $applyDestMatch) {
            $outer->where($applySourceMatch)->orWhere($applyDestMatch);
        });

        return $query;
    }

    /**
     * احتساب عدد السندات الواردة بانتظار تأكيد الاستلام للمستخدم الحالي (لشارة التنبيه في الواجهة)
     */
    public function countPendingIncoming(?User $user): int
    {
        $query = StockTransfer::query();
        $this->applyScopeToQuery($query, $user, 'pending_incoming');

        return $query->count();
    }
}
