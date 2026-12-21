<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\JournalEntry;
use App\Models\Account;
use App\Models\Supplier;
use App\Models\Store;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Treasury;
use App\Models\Bank;
use App\Services\StockMovementService;
use App\Services\JournalEntryService;
use App\Services\LicenseService;
use App\Services\BatchStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Exception;

class PurchaseService
{
    protected $stockService;
    protected $journalService;
    protected $licenseService;
    protected $batchService;

    public function __construct(
        StockMovementService $stockService,
        JournalEntryService $journalService,
        LicenseService $licenseService,
        BatchStockService $batchService
    ) {
        $this->stockService = $stockService;
        $this->journalService = $journalService;
        $this->licenseService = $licenseService;
        $this->batchService = $batchService;
    }

    /**
     * معالجة وحفظ فاتورة مشتريات أو مرتجع جديدة (مسودة أو مرحلة مباشرة) مع دعم التكلفة الأجنبية وأقل هامش ربح والتشغيلات
     */
    public function createPurchase(array $data, int $userId): Purchase
    {
        // فحص صلاحية الترخيص ومنع الإضافة أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($data, $userId) {
            $status = $data['status'] ?? Purchase::STATUS_CONFIRMED;
            $updatePricing = array_key_exists('update_pricing', $data)
                ? (bool) $data['update_pricing']
                : true;

            $items = $data['items'];
            unset($data['items']);

            $purchaseData = array_merge($data, [
                'user_id'        => $userId,
                'status'         => $status,
                'update_pricing' => $updatePricing,
            ]);

            if ($status === Purchase::STATUS_CONFIRMED) {
                $purchaseData['confirmed_by'] = $userId;
                $purchaseData['confirmed_at'] = now();
            } else {
                $purchaseData['confirmed_by'] = null;
                $purchaseData['confirmed_at'] = null;
            }

            $purchase = Purchase::create($purchaseData);

            foreach ($items as $item) {
                // جلب سطر الوحدة المحدد من مصفوفة الأصناف لضمان سلامة معاملات التحويل والتكلفة
                $itemUnit = ItemUnit::with('unit')
                    ->where('item_id', $item['item_id'])
                    ->where('id', $item['item_unit_id'])
                    ->firstOrFail();

                $lineBatchFields = $this->preparePurchaseItemBatchFields($item);

                $purchase->items()->create([
                    'item_id'               => $item['item_id'],
                    'item_unit_id'          => $itemUnit->id,
                    'item_batch_id'         => $lineBatchFields['item_batch_id'],
                    'batch_number'          => $lineBatchFields['batch_number'],
                    'quantity'              => $item['quantity'],
                    'unit_cost'             => $item['unit_cost'],
                    'foreign_unit_cost'     => $item['foreign_unit_cost'] ?? null,
                    'profit_margin'         => $item['profit_margin'] ?? 0.00,
                    'min_margin_percentage' => array_key_exists('min_margin_percentage', $item) && $item['min_margin_percentage'] !== ''
                        ? $item['min_margin_percentage']
                        : null,
                    'selling_price'         => $item['selling_price'] ?? null,
                    'expiry_date'           => $lineBatchFields['expiry_date'],
                    'subtotal'              => $item['subtotal'],
                    'discount_amount'       => $item['discount_amount'] ?? 0.00,
                    'grand_total'           => $item['grand_total'],
                ]);
            }

            // تنفيذ الأثر المخزني والمالي وتحديث الأسعار فقط إذا كانت الفاتورة مؤكدة
            if ($purchase->isConfirmed()) {
                $this->applyConfirmedEffects($purchase, $updatePricing);
            }

            return $purchase->load([
                'items.purchase',
                'items.batch',
                'items.item.stocks',
                'items.item.units.unit',
                'items.itemUnit.unit',
                'currency',
                'store',
                'costCenter',
                'treasury',
                'bank',
                'supplier',
                'user',
                'confirmer',
            ]);
        });
    }

    /**
     * معالجة تعديل وتحديث فاتورة قائمة (سواء كانت مسودة أو مؤكدة أو تحويل مسودة إلى مؤكدة)
     */
    public function updatePurchase(Purchase $purchase, array $data, ?int $actorUserId = null): Purchase
    {
        // فحص صلاحية الترخيص ومنع التعديل أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($purchase, $data, $actorUserId) {
            $wasConfirmed = $purchase->isConfirmed();
            $targetStatus = $data['status'] ?? ($purchase->status ?: Purchase::STATUS_CONFIRMED);

            if ($wasConfirmed && $targetStatus === Purchase::STATUS_DRAFT) {
                throw new Exception('لا يمكن إعادة فاتورة مؤكدة ومرحّلة إلى وضع المسودة.');
            }

            $updatePricing = array_key_exists('update_pricing', $data)
                ? (bool) $data['update_pricing']
                : (bool) ($purchase->update_pricing ?? false);

            $affectedBatchIds = [];

            // في حال كانت الفاتورة مؤكدة مسبقاً، نعكس أثرها المخزني والمالي القديم قبل إعادة الترحيل
            if ($wasConfirmed) {
                $affectedBatchIds = $this->stockService->clearDocumentMovements($purchase->invoice_number);

                if ($purchase->journal_entry_id) {
                    $oldEntry = JournalEntry::find($purchase->journal_entry_id);
                    if ($oldEntry) {
                        $this->journalService->deleteEntry($oldEntry);
                        $oldEntry->forceDelete();
                    }
                }
            }

            $items = $data['items'];
            unset($data['items']);

            $updateData = array_merge($data, [
                'status'         => $targetStatus,
                'update_pricing' => $updatePricing,
            ]);

            if ($wasConfirmed) {
                $updateData['journal_entry_id'] = null;
            }

            // توثيق بيانات الاعتماد عند تحويل المسودة إلى فاتورة مؤكدة
            if (!$wasConfirmed && $targetStatus === Purchase::STATUS_CONFIRMED) {
                $updateData['confirmed_by'] = $actorUserId ?? Auth::id();
                $updateData['confirmed_at'] = now();
            }

            $purchase->update($updateData);
            $purchase->items()->delete();

            foreach ($items as $item) {
                // جلب سطر الوحدة المحدد من مصفوفة الأصناف
                $itemUnit = ItemUnit::with('unit')
                    ->where('item_id', $item['item_id'])
                    ->where('id', $item['item_unit_id'])
                    ->firstOrFail();

                $lineBatchFields = $this->preparePurchaseItemBatchFields($item);

                $purchase->items()->create([
                    'item_id'               => $item['item_id'],
                    'item_unit_id'          => $itemUnit->id,
                    'item_batch_id'         => $lineBatchFields['item_batch_id'],
                    'batch_number'          => $lineBatchFields['batch_number'],
                    'quantity'              => $item['quantity'],
                    'unit_cost'             => $item['unit_cost'],
                    'foreign_unit_cost'     => $item['foreign_unit_cost'] ?? null,
                    'profit_margin'         => $item['profit_margin'] ?? 0.00,
                    'min_margin_percentage' => array_key_exists('min_margin_percentage', $item) && $item['min_margin_percentage'] !== ''
                        ? $item['min_margin_percentage']
                        : null,
                    'selling_price'         => $item['selling_price'] ?? null,
                    'expiry_date'           => $lineBatchFields['expiry_date'],
                    'subtotal'              => $item['subtotal'],
                    'discount_amount'       => $item['discount_amount'] ?? 0.00,
                    'grand_total'           => $item['grand_total'],
                ]);
            }

            // تنفيذ الأثر المخزني والمالي وتحديث الأسعار فقط إذا أصبحت الفاتورة في حالة مؤكدة
            if ($purchase->isConfirmed()) {
                $newlyTouchedBatchIds = $this->applyConfirmedEffects($purchase, $updatePricing);
                $this->batchService->assertBatchesNonNegative(
                    array_merge($affectedBatchIds, $newlyTouchedBatchIds)
                );
            }

            return $purchase->load([
                'items.purchase',
                'items.batch',
                'items.item.stocks',
                'items.item.units.unit',
                'items.itemUnit.unit',
                'currency',
                'store',
                'costCenter',
                'treasury',
                'bank',
                'supplier',
                'user',
                'confirmer',
            ]);
        });
    }

    /**
     * اعتماد وترحيل فاتورة موجودة في وضع المسودة مباشرة (من القائمة أو من شاشة الفاتورة)
     */
    public function confirmPurchase(Purchase $purchase, int $userId, ?bool $updatePricingOverride = null): Purchase
    {
        // فحص صلاحية الترخيص ومنع الترحيل أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($purchase, $userId, $updatePricingOverride) {
            /** @var Purchase $lockedPurchase */
            $lockedPurchase = Purchase::with('items')
                ->lockForUpdate()
                ->findOrFail($purchase->id);

            if ($lockedPurchase->isConfirmed()) {
                throw new Exception('هذه الفاتورة مؤكدة ومرحّلة مسبقاً.');
            }

            if ($lockedPurchase->items->isEmpty()) {
                throw new Exception('لا يمكن تأكيد فاتورة لا تحتوي على أي أصناف.');
            }

            // تدقيق سلامة الكميات وهوامش الربح ووحدة مخزن الجملة قبل الاعتماد النهائي
            $storeModel = Store::find((int) $lockedPurchase->store_id);
            $unitPolicy = app(StoreUnitPolicyService::class);

            foreach ($lockedPurchase->items as $index => $item) {
                $rowNumber = $index + 1;

                if ((float) $item->quantity <= 0) {
                    throw new Exception("السطر رقم ({$rowNumber}): لا يمكن اعتماد كمية صفر أو أقل.");
                }

                if ($storeModel && $storeModel->wholesale_only) {
                    $itemUnit = ItemUnit::with(['unit', 'item.baseUnit', 'item.units.unit'])->find($item->item_unit_id);
                    if ($itemUnit && $itemUnit->item) {
                        $unitPolicy->assertAllowedUnitForStore($storeModel, $itemUnit->item, $itemUnit, "items.{$index}.item_unit_id");
                    }
                }

                if (
                    $lockedPurchase->invoice_type === 'purchase'
                    && (float) $item->unit_cost > 0
                    && $item->min_margin_percentage !== null
                    && (float) $item->min_margin_percentage > 0
                ) {
                    $minMargin = round((float) $item->min_margin_percentage, 2);
                    $profitMargin = round((float) ($item->profit_margin ?? 0), 2);

                    if ($profitMargin < $minMargin) {
                        throw new Exception(
                            "السطر رقم ({$rowNumber}): نسبة الربح ({$profitMargin}%) أقل من الحد الأدنى المسموح به ({$minMargin}%)."
                        );
                    }
                }
            }

            $shouldUpdatePricing = $updatePricingOverride !== null
                ? $updatePricingOverride
                : (bool) ($lockedPurchase->update_pricing ?? true);

            $lockedPurchase->update([
                'status'         => Purchase::STATUS_CONFIRMED,
                'update_pricing' => $shouldUpdatePricing,
                'confirmed_by'   => $userId,
                'confirmed_at'   => now(),
            ]);

            $this->applyConfirmedEffects($lockedPurchase, $shouldUpdatePricing);

            return $lockedPurchase->load([
                'items.purchase',
                'items.batch',
                'items.item.stocks',
                'items.item.units.unit',
                'items.itemUnit.unit',
                'currency',
                'store',
                'costCenter',
                'treasury',
                'bank',
                'supplier',
                'user',
                'confirmer',
            ]);
        });
    }

    /**
     * حذف أرشيفي للفاتورة وعكس الأثر اللوجستي والمالي بالكامل (للفواتير المؤكدة فقط)
     */
    public function deletePurchase(Purchase $purchase): void
    {
        // فحص صلاحية الترخيص ومنع الحذف أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        DB::transaction(function () use ($purchase) {
            if ($purchase->isConfirmed()) {
                // منع حذف الفاتورة إذا تم صرف كميات بالفعل من أي تشغيلة وردت فيها
                $this->batchService->assertDocumentBatchesCanReverse($purchase->invoice_number);

                $this->stockService->clearDocumentMovements($purchase->invoice_number);

                if ($purchase->journal_entry_id) {
                    $oldEntry = JournalEntry::find($purchase->journal_entry_id);
                    if ($oldEntry) {
                        $this->journalService->deleteEntry($oldEntry);
                    }
                }
            }

            $purchase->delete();
        });
    }

    /**
     * تجهيز وتطبيع حقول التشغيلة لسطر المشتريات قبل الحفظ
     *
     * @return array{item_batch_id: int|null, batch_number: string|null, expiry_date: string|null}
     */
    protected function preparePurchaseItemBatchFields(array $item): array
    {
        $itemBatchId = !empty($item['item_batch_id']) ? (int) $item['item_batch_id'] : null;
        $rawBatch = isset($item['batch_number']) ? trim((string) $item['batch_number']) : '';
        $normalizedBatch = $rawBatch !== ''
            ? ItemBatch::normalizeBatchNumber($rawBatch)
            : null;
        $expiryDate = !empty($item['expiry_date'])
            ? Carbon::parse($item['expiry_date'])->format('Y-m-d')
            : null;

        if ($itemBatchId !== null && ($normalizedBatch === null || $expiryDate === null)) {
            $existingBatch = ItemBatch::find($itemBatchId);
            if ($existingBatch) {
                $normalizedBatch = $normalizedBatch ?? $existingBatch->batch_number;
                $expiryDate = $expiryDate ?? $existingBatch->expiry_date?->format('Y-m-d');
            }
        }

        return [
            'item_batch_id' => $itemBatchId,
            'batch_number'  => $normalizedBatch,
            'expiry_date'   => $expiryDate,
        ];
    }

    /**
     * تطبيق الآثار المخزنية والمالية وتحديث التسعير والتشغيلات للفاتورة المؤكدة
     *
     * @return array<int, int>
     */
    protected function applyConfirmedEffects(Purchase $purchase, bool $shouldUpdatePricing): array
    {
        $purchaseItems = $purchase->items()->with(['item', 'itemUnit.unit'])->get();
        $touchedBatchIds = [];

        foreach ($purchaseItems as $purchaseItem) {
            $itemUnit = $purchaseItem->itemUnit ?? ItemUnit::with('unit')
                ->where('item_id', $purchaseItem->item_id)
                ->where('id', $purchaseItem->item_unit_id)
                ->firstOrFail();

            $qty = $purchase->invoice_type === 'purchase'
                ? (float) $purchaseItem->quantity
                : -(float) $purchaseItem->quantity;
            $unitName = $itemUnit->unit->name ?? 'حبة';
            $unitFactor = (float) $itemUnit->conversion_factor;

            $itemModel = $purchaseItem->item ?? Item::find($purchaseItem->item_id);
            $resolvedBatchId = null;

            // 1. معالجة التشغيلة (Batch) إذا كان الصنف خاضعاً لتتبع التشغيلات
            if ($itemModel && $itemModel->usesBatchTracking()) {
                $expiryStr = $purchaseItem->expiry_date
                    ? Carbon::parse($purchaseItem->expiry_date)->format('Y-m-d')
                    : null;

                if ($purchase->invoice_type === 'purchase') {
                    $baseUnitCost = $unitFactor > 0
                        ? round((float) $purchaseItem->unit_cost / $unitFactor, 4)
                        : (float) $purchaseItem->unit_cost;

                    $batch = $this->batchService->resolveBatchForInbound(
                        $purchaseItem->item_id,
                        (int) $purchase->store_id,
                        null,
                        $purchaseItem->batch_number,
                        $expiryStr,
                        $baseUnitCost,
                        $purchase->supplier_id ? (int) $purchase->supplier_id : null
                    );

                    $resolvedBatchId = $batch->id;
                    $purchaseItem->update([
                        'item_batch_id' => $batch->id,
                        'batch_number'  => $batch->batch_number,
                        'expiry_date'   => $batch->expiry_date?->format('Y-m-d'),
                    ]);
                } else {
                    $batch = $this->batchService->resolveExistingBatch(
                        $purchaseItem->item_id,
                        (int) $purchase->store_id,
                        $purchaseItem->item_batch_id,
                        $purchaseItem->batch_number,
                        $expiryStr
                    );

                    $requiredBaseReturn = round((float) $purchaseItem->quantity * $unitFactor, 4);
                    if (((float) $batch->current_quantity + 0.0001) < $requiredBaseReturn) {
                        $storeModel = Store::find((int) $purchase->store_id);
                        $unitPolicy = app(StoreUnitPolicyService::class);
                        $availLabel = ($storeModel && $storeModel->wholesale_only)
                            ? $unitPolicy->formatErrorStockLabel($storeModel, $itemModel, (float) $batch->current_quantity)
                            : (string) $batch->current_quantity;
                        $reqLabel = ($storeModel && $storeModel->wholesale_only)
                            ? $unitPolicy->formatErrorStockLabel($storeModel, $itemModel, $requiredBaseReturn)
                            : (string) $requiredBaseReturn;

                        throw ValidationException::withMessages([
                            'items' => [
                                "الرصيد المتوفر في التشغيلة [{$batch->batch_number}] للصنف [{$itemModel->name}] هو ({$availLabel})، ولا يكفي لإرجاع ({$reqLabel})."
                            ],
                        ]);
                    }

                    $resolvedBatchId = $batch->id;
                    $purchaseItem->update([
                        'item_batch_id' => $batch->id,
                        'batch_number'  => $batch->batch_number,
                        'expiry_date'   => $batch->expiry_date?->format('Y-m-d'),
                    ]);
                }

                $touchedBatchIds[] = $resolvedBatchId;
            }

            // 2. محرك اعتماد سعر آخر شراء وتحديث كرت الصنف والعملة والهوامش والأسعار (بشرط تفعيل خيار update_pricing)
            if ($shouldUpdatePricing && $purchase->invoice_type === 'purchase' && $itemModel) {
                $this->syncItemCostsAndPrices(
                    $purchase,
                    $itemModel,
                    $itemUnit,
                    [
                        'unit_cost'             => $purchaseItem->unit_cost,
                        'foreign_unit_cost'     => $purchaseItem->foreign_unit_cost,
                        'profit_margin'         => $purchaseItem->profit_margin,
                        'min_margin_percentage' => $purchaseItem->min_margin_percentage,
                        'selling_price'         => $purchaseItem->selling_price,
                        'expiry_date'           => $purchaseItem->expiry_date
                            ? Carbon::parse($purchaseItem->expiry_date)->format('Y-m-d')
                            : null,
                    ],
                    $unitFactor
                );
            }

            // 3. تسجيل الحركة المخزنية وتحديث الـ Cache والتشغيلة بمعرف المصفوفة
            $this->stockService->recordMovement(
                $purchaseItem->item_id,
                $purchase->store_id,
                $itemUnit->id,
                $purchase->invoice_type === 'purchase' ? 'purchase' : 'adjustment',
                $purchase->invoice_number,
                $unitName,
                $qty,
                $unitFactor,
                (float) $purchaseItem->unit_cost,
                $purchase->notes,
                null,
                $resolvedBatchId
            );
        }

        // توليد القيد المالي وربط الـ ID الناتج بالفاتورة
        $journalEntry = $this->generateJournalEntry($purchase);
        $purchase->update(['journal_entry_id' => $journalEntry->id]);

        return array_values(array_unique($touchedBatchIds));
    }

    /**
     * مزامنة تكاليف الوحدات وسعر الصنف والعملة وأقل هامش ربح والتكلفة الأجنبية وفق معيار سعر آخر شراء
     */
    protected function syncItemCostsAndPrices(Purchase $purchase, Item $itemModel, ItemUnit $purchasedUnit, array $itemData, float $unitFactor): void
    {
        // 1. تحديث بيانات كرت الصنف الأساسي (العملة المرجعية للشراء، هامش الربح، أقل هامش ربح، وتاريخ الصلاحية)
        $itemUpdateData = [];

        if ($purchase->currency_id) {
            $itemUpdateData['purchase_currency_id'] = $purchase->currency_id;
        }

        if (isset($itemData['profit_margin']) && !is_null($itemData['profit_margin'])) {
            $itemUpdateData['profit_margin'] = (float) $itemData['profit_margin'];
        }

        if (
            array_key_exists('min_margin_percentage', $itemData)
            && !is_null($itemData['min_margin_percentage'])
            && $itemData['min_margin_percentage'] !== ''
        ) {
            $itemUpdateData['min_margin_percentage'] = (float) $itemData['min_margin_percentage'];
        }

        // عند تفعيل الباتش يتولى StockMovementService تحديث expiry_date بأقرب صلاحية نشطة تلقائياً
        if (!$itemModel->usesBatchTracking() && isset($itemData['expiry_date']) && !empty($itemData['expiry_date'])) {
            $itemUpdateData['expiry_date'] = $itemData['expiry_date'];
        }

        if (!empty($itemUpdateData)) {
            $itemModel->update($itemUpdateData);
        }

        // 2. معالجة وتدقيق التكلفة المحلية والأجنبية وسعر الصرف
        $exchangeRate = (float) ($purchase->exchange_rate > 0 ? $purchase->exchange_rate : 1.00);
        $unitCost = (float) ($itemData['unit_cost'] ?? 0);
        $foreignUnitCost = isset($itemData['foreign_unit_cost']) && !is_null($itemData['foreign_unit_cost']) && (float) $itemData['foreign_unit_cost'] > 0
            ? (float) $itemData['foreign_unit_cost']
            : null;

        // اشتقاق التكلفة الأجنبية إذا كانت غير مرسلة وكانت الفاتورة بعملة ذات سعر صرف
        if ($foreignUnitCost === null && $purchase->currency_id && $exchangeRate > 0 && $unitCost > 0) {
            $foreignUnitCost = $unitCost / $exchangeRate;
        } elseif ($unitCost <= 0 && $foreignUnitCost !== null && $exchangeRate > 0) {
            $unitCost = $foreignUnitCost * $exchangeRate;
        }

        // 3. حساب تكلفة الوحدة الصغرى القياسية
        $unitFactor = (float) ($unitFactor > 0 ? $unitFactor : 1.00);
        $newBaseCost = $unitCost / $unitFactor;
        $newBaseForeignCost = $foreignUnitCost !== null ? ($foreignUnitCost / $unitFactor) : null;

        // 4. جلب كافة وحدات الصنف ومزامنة تكلفتها بناءً على معامل تحويل كل وحدة
        $allUnits = ItemUnit::with('prices')->where('item_id', $itemModel->id)->get();
        $margin = (float) ($itemModel->profit_margin ?? 0);
        $pricingPolicy = $itemModel->pricing_policy ?? 'manual';
        $roundingRule = $itemModel->rounding_rule ?? 'none';

        foreach ($allUnits as $unit) {
            $factor = (float) ($unit->conversion_factor > 0 ? $unit->conversion_factor : 1.00);
            $calculatedCost = round($newBaseCost * $factor, 4);
            $calculatedForeignCost = $newBaseForeignCost !== null ? round($newBaseForeignCost * $factor, 4) : $unit->foreign_cost;

            $unitUpdates = [
                'cost'         => $calculatedCost,
                'foreign_cost' => $calculatedForeignCost,
            ];

            // إذا كانت هذه الوحدة هي المشتراة وتم إدخال سعر بيع صريح لها
            if ($unit->id === $purchasedUnit->id && isset($itemData['selling_price']) && !is_null($itemData['selling_price'])) {
                $unitUpdates['price'] = (float) $itemData['selling_price'];
            } elseif ($pricingPolicy === 'auto_indexed' && $margin > 0) {
                // احتساب سعر البيع تلقائياً إذا كانت السياسة auto_indexed
                $rawPrice = $calculatedCost * (1 + ($margin / 100));
                $unitUpdates['price'] = $this->applyRounding($rawPrice, $roundingRule);
            }

            $unit->update($unitUpdates);

            // تحديث فئات الأسعار التابعة للوحدة في حال التسعير التلقائي
            if ($pricingPolicy === 'auto_indexed' && isset($unitUpdates['price']) && $unit->prices->isNotEmpty()) {
                foreach ($unit->prices as $priceRow) {
                    $discount = (float) ($priceRow->discount_percentage ?? 0);
                    $discountedPrice = $unitUpdates['price'] * (1 - ($discount / 100));
                    $priceRow->update([
                        'price' => $this->applyRounding($discountedPrice, $roundingRule),
                    ]);
                }
            }
        }
    }

    /**
     * تطبيق قواعد التقريب السعري المعتمدة في النظام
     */
    private function applyRounding(float $price, string $rule = 'none'): float
    {
        if ($price <= 0) {
            return 0.00;
        }

        switch ($rule) {
            case 'nearest_50':
                return round($price / 50) * 50;
            case 'nearest_100':
                return round($price / 100) * 100;
            case 'nearest_500':
                return round($price / 500) * 500;
            case 'psychological_90':
                $base = 100;
                $ending = 90;
                if ($price <= $ending) {
                    return (float) $ending;
                }
                $remainder = fmod($price, $base);
                $baseFloor = floor($price / $base) * $base;
                return (float) ($remainder <= $ending ? $baseFloor + $ending : $baseFloor + $base + $ending);
            case 'psychological_900':
                $base = 1000;
                $ending = 900;
                if ($price <= $ending) {
                    return (float) $ending;
                }
                $remainder = fmod($price, $base);
                $baseFloor = floor($price / $base) * $base;
                return (float) ($remainder <= $ending ? $baseFloor + $ending : $baseFloor + $base + $ending);
            default:
                return round($price, 2);
        }
    }

    /**
     * توليد القيد المحاسبي المتوافق مع حسابات الشجرة التجميعية الثابتة والـ Sub-ledgers
     */
    private function generateJournalEntry(Purchase $purchase): JournalEntry
    {
        $lines = [];

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $treasuryAccount  = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $bankAccount      = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $supplierAccount  = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();

        $financialAccountId = null;
        $financialSubLedgerType = null;
        $financialSubLedgerId = null;
        $paymentLabel = '';

        if ($purchase->payment_type === 'cash') {
            $financialAccountId = $treasuryAccount->id;
            $financialSubLedgerType = Treasury::class;
            $financialSubLedgerId = $purchase->treasury_id;
            $paymentLabel = 'صرف نقدي من خزينة بموجب فاتورة مشتريات رقم: ';
        } elseif ($purchase->payment_type === 'card') {
            $financialAccountId = $bankAccount->id;
            $financialSubLedgerType = Bank::class;
            $financialSubLedgerId = $purchase->bank_id;
            $paymentLabel = 'صرف بنكي/شبكة بموجب فاتورة مشتريات رقم: ';
        } else {
            $financialAccountId = $supplierAccount->id;
            $financialSubLedgerType = Supplier::class;
            $financialSubLedgerId = $purchase->supplier_id;
            $paymentLabel = 'مستحقات المورد بموجب فاتورة مشتريات رقم: ';
        }

        if ($purchase->invoice_type === 'purchase') {
            $lines[] = [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $purchase->cost_center_id,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $purchase->store_id,
                'debit'           => $purchase->grand_total,
                'credit'          => 0.00,
                'line_notes'      => 'إثبات بضاعة واردة بموجب فاتورة مشتريات رقم: ' . $purchase->invoice_number,
            ];

            $lines[] = [
                'account_id'      => $financialAccountId,
                'sub_ledger_type' => $financialSubLedgerType,
                'sub_ledger_id'   => $financialSubLedgerId,
                'debit'           => 0.00,
                'credit'          => $purchase->grand_total,
                'line_notes'      => $paymentLabel . $purchase->invoice_number,
            ];
        } else {
            $lines[] = [
                'account_id'      => $financialAccountId,
                'sub_ledger_type' => $financialSubLedgerType,
                'sub_ledger_id'   => $financialSubLedgerId,
                'debit'           => $purchase->grand_total,
                'credit'          => 0.00,
                'line_notes'      => 'تسوية استرداد مالي/تخفيض التزام بموجب مرتجع مشتريات رقم: ' . $purchase->invoice_number,
            ];

            $lines[] = [
                'account_id'      => $inventoryAccount->id,
                'cost_center_id'  => $purchase->cost_center_id,
                'sub_ledger_type' => Store::class,
                'sub_ledger_id'   => $purchase->store_id,
                'debit'           => 0.00,
                'credit'          => $purchase->grand_total,
                'line_notes'      => 'خروج بضاعة بموجب مرتجع مشتريات رقم: ' . $purchase->invoice_number,
            ];
        }

        return $this->journalService->createEntry([
            'entry_number' => $purchase->invoice_number,
            'entry_date'   => Carbon::parse($purchase->invoice_date)->format('Y-m-d'),
            'type'         => 'journal',
            'notes'        => $purchase->notes ?? 'قيد تلقائي ناتج عن نظام اللوجستيات والمشتريات المطور',
            'user_id'      => $purchase->user_id,
            'lines'        => $lines,
        ]);
    }
}