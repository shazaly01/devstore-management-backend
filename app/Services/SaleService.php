<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleItemBatch;
use App\Models\SalesRepresentative;
use App\Models\JournalEntry;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\ItemStock;
use App\Models\Setting;
use App\Models\Treasury;
use App\Models\Bank;
use App\Models\Store;
use App\Models\ItemComponent;
use App\Services\StockMovementService;
use App\Services\JournalEntryService;
use App\Services\InvoicePdfService;
use App\Services\LicenseService;
use App\Services\BatchStockService;
use App\Services\InstallmentService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Exception;

class SaleService
{
    protected $stockService;
    protected $journalService;
    protected $pdfService;
    protected $licenseService;
    protected $batchService;
    protected $installmentService;

    public function __construct(
        StockMovementService $stockService,
        JournalEntryService $journalService,
        InvoicePdfService $pdfService,
        LicenseService $licenseService,
        BatchStockService $batchService,
        InstallmentService $installmentService
    ) {
        $this->stockService = $stockService;
        $this->journalService = $journalService;
        $this->pdfService = $pdfService;
        $this->licenseService = $licenseService;
        $this->batchService = $batchService;
        $this->installmentService = $installmentService;
    }

    /**
     * جلب فواتير المبيعات ممررة عبر الـ Pagination مع تطبيق الفلاتر المتقدمة ونطاق التاريخ
     */
    public function getPaginatedSales(array $filters = [], int $perPage = 15)
    {
        $relations = ['store', 'costCenter', 'customer', 'salesRepresentative', 'collectionRepresentative', 'user', 'confirmer', 'items.item', 'items.itemUnit.unit', 'treasury', 'bank'];

        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
            $relations[] = 'items.batchAllocations';
        }

        if (Setting::get('sales_enable_installments', false)) {
            $relations[] = 'installments';
        }

        $query = Sale::with($relations);

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['invoice_type'])) {
            $query->where('invoice_type', $filters['invoice_type']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }

        if (!empty($filters['store_id'])) {
            $query->where('store_id', $filters['store_id']);
        }

        if (!empty($filters['cost_center_id'])) {
            $query->where('cost_center_id', $filters['cost_center_id']);
        }

        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', $filters['customer_id']);
        }

        if (!empty($filters['sales_representative_id'])) {
            $query->where('sales_representative_id', $filters['sales_representative_id']);
        }

        if (!empty($filters['collection_representative_id'])) {
            $query->where('collection_representative_id', $filters['collection_representative_id']);
        }

        if (!empty($filters['from_date'])) {
            $query->whereDate('invoice_date', '>=', $filters['from_date']);
        }

        if (!empty($filters['to_date'])) {
            $query->whereDate('invoice_date', '<=', $filters['to_date']);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * جلب ملخص مبيعات ومرتجعات المستخدم الحالي لتاريخ محدد (افتراضياً اليوم)
     * مفصلاً بدقة بين النقدي والبنكي والآجل وفق نفس منطق القيود المحاسبية.
     */
    public function getUserDailySummary(int $userId, ?string $date = null): array
    {
        $targetDate = $date
            ? Carbon::parse($date)->toDateString()
            : Carbon::today()->toDateString();

        $records = Sale::query()
            ->select(['id', 'invoice_type', 'payment_type', 'cash_amount', 'bank_amount', 'grand_total'])
            ->where('status', Sale::STATUS_CONFIRMED)
            ->where('user_id', $userId)
            ->whereDate('invoice_date', $targetDate)
            ->get();

        $salesCash = 0.0;
        $salesBank = 0.0;
        $salesCredit = 0.0;
        $salesTotal = 0.0;
        $salesCount = 0;

        $returnsCash = 0.0;
        $returnsBank = 0.0;
        $returnsCredit = 0.0;
        $returnsTotal = 0.0;
        $returnsCount = 0;

        foreach ($records as $record) {
            $invoiceTotal = round((float) $record->grand_total, 2);

            if ($record->invoice_type === 'sale') {
                $salesCount++;
                $salesTotal += $invoiceTotal;

                if ($record->cash_amount !== null || $record->bank_amount !== null) {
                    $cashAmount = round((float) ($record->cash_amount ?? 0), 2);
                    $bankAmount = round((float) ($record->bank_amount ?? 0), 2);
                    $creditAmount = round(max(0.0, $invoiceTotal - $cashAmount - $bankAmount), 2);
                } else {
                    $cashAmount = $record->payment_type === 'cash' ? $invoiceTotal : 0.0;
                    $bankAmount = $record->payment_type === 'card' ? $invoiceTotal : 0.0;
                    $creditAmount = $record->payment_type === 'credit' ? $invoiceTotal : 0.0;
                }

                $salesCash += $cashAmount;
                $salesBank += $bankAmount;
                $salesCredit += $creditAmount;
            } elseif ($record->invoice_type === 'return') {
                $returnsCount++;
                $returnsTotal += $invoiceTotal;

                if ($record->payment_type === 'cash') {
                    $returnsCash += $invoiceTotal;
                } elseif ($record->payment_type === 'card') {
                    $returnsBank += $invoiceTotal;
                } else {
                    $returnsCredit += $invoiceTotal;
                }
            }
        }

        return [
            'date'          => $targetDate,
            'sales_count'   => $salesCount,
            'returns_count' => $returnsCount,
            'cash_total'    => round($salesCash - $returnsCash, 2),
            'bank_total'    => round($salesBank - $returnsBank, 2),
            'credit_total'  => round($salesCredit - $returnsCredit, 2),
            'sales_total'   => round($salesTotal, 2),
            'returns_total' => round($returnsTotal, 2),
            'net_total'     => round($salesTotal - $returnsTotal, 2),
        ];
    }

    /**
     * معالجة وحفظ فاتورة مبيعات أو مرتجع جديدة بالكامل (مسودة بدون أثر، أو مؤكدة بترحيل فوري كامل)
     */
    public function createSale(array $data, int $userId): Sale
    {
        // فحص صلاحية الترخيص ومنع إنشاء المبيعات أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($data, $userId) {
            $status = $data['status'] ?? Sale::STATUS_CONFIRMED;
            $source = $data['source'] ?? Sale::SOURCE_WEB;
            $isConfirmed = $status === Sale::STATUS_CONFIRMED;

            $saleData = array_merge($data, [
                'user_id'      => $userId,
                'status'       => $status,
                'source'       => $source,
                'confirmed_by' => $isConfirmed ? $userId : null,
                'confirmed_at' => $isConfirmed ? now() : null,
            ]);

            $items = $saleData['items'];
            $installmentsData = $saleData['installments'] ?? null;
            $storeId = (int) $saleData['store_id'];
            $invoiceType = $saleData['invoice_type'] ?? 'sale';

            if ($isConfirmed) {
                $this->assertConfirmedPaymentChannels($saleData);

                // فحص المخزون قبل إنشاء الفاتورة المؤكدة وحجز الكميات
                $this->validateStockAvailability(
                    $items,
                    $storeId,
                    $invoiceType,
                    $userId
                );
            }

            unset($saleData['items'], $saleData['installments']);
            $saleData = array_merge($saleData, $this->resolveSalesRepresentativeCommission($saleData));
            $sale = Sale::create($saleData);

            $createdItemsMeta = [];
            foreach ($items as $item) {
                $itemUnit = ItemUnit::with(['unit', 'item.baseUnit'])
                    ->where('item_id', $item['item_id'])
                    ->where('id', $item['item_unit_id'])
                    ->firstOrFail();

                // حفظ سطر الفاتورة
                $saleItem = $sale->items()->create([
                    'item_id'         => $item['item_id'],
                    'item_unit_id'    => $itemUnit->id,
                    'item_batch_id'   => !empty($item['item_batch_id']) ? (int) $item['item_batch_id'] : null,
                    'batch_number'    => $item['batch_number'] ?? null,
                    'expiry_date'     => $item['expiry_date'] ?? null,
                    'quantity'        => $item['quantity'],
                    'unit_price'      => $item['unit_price'],
                    'price_type'      => $item['price_type'] ?? 'default',
                    'subtotal'        => $item['subtotal'],
                    'discount_amount' => $item['discount_amount'] ?? 0.00,
                    'grand_total'     => $item['grand_total'],
                ]);

                $createdItemsMeta[] = [
                    'sale_item'     => $saleItem,
                    'item_unit'     => $itemUnit,
                    'item_batch_id' => !empty($item['item_batch_id']) ? (int) $item['item_batch_id'] : null,
                    'batch_number'  => $item['batch_number'] ?? null,
                    'expiry_date'   => $item['expiry_date'] ?? null,
                ];
            }

            // تطبيق الأثر المخزني والمالي والأقساط فقط عند التأكيد
            if ($isConfirmed) {
                $this->applyConfirmedEffects(
                    $sale,
                    $createdItemsMeta,
                    $installmentsData
                );
            }

            return $sale->load($this->saleDisplayRelations());
        });
    }

    /**
     * معالجة تعديل وتحديث فاتورة مبيعات قائمة (مسودة أو مؤكدة، أو ترقية مسودة إلى مؤكدة)
     */
    public function updateSale(Sale $sale, array $data, ?int $actorUserId = null): Sale
    {
        // فحص صلاحية الترخيص ومنع التعديل أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($sale, $data, $actorUserId) {
            $wasConfirmed = $sale->isConfirmed();
            $targetStatus = $data['status'] ?? ($sale->status ?? Sale::STATUS_CONFIRMED);

            if ($wasConfirmed && $targetStatus === Sale::STATUS_DRAFT) {
                throw new Exception('لا يمكن إعادة فاتورة مبيعات مؤكدة ومرحّلة إلى وضع المسودة.');
            }

            $oldInvoiceType = $sale->invoice_type;
            $oldParentId = $sale->parent_id ? (int) $sale->parent_id : null;

            $reusableBatchCaps = [];
            $affectedBatchIds = [];
            $existingEntry = null;

            if ($wasConfirmed) {
                // منع تعديل فاتورة مبيعات خاضعة للتشغيلات إذا كان عليها مرتجع قائم لحماية دقة أرصدة الباتشات
                $this->assertBatchTrackedSaleHasNoActiveReturns($sale, 'تعديل');

                // التقاط كميات التشغيلات المخصصة سابقاً في الفاتورة قبل مسحها لحماية الفواتير التي انتهت صلاحية باتشها بعد البيع
                if ($sale->invoice_type === 'sale') {
                    $oldAllocations = SaleItemBatch::where('sale_id', $sale->id)->get();
                    foreach ($oldAllocations as $oldAlloc) {
                        $bId = (int) $oldAlloc->item_batch_id;
                        $reusableBatchCaps[$bId] = ($reusableBatchCaps[$bId] ?? 0.0) + (float) $oldAlloc->base_quantity;
                    }
                }

                // حذف تخصيصات التشغيلات القديمة نهائياً قبل إعادة بناء السطور
                SaleItemBatch::where('sale_id', $sale->id)->forceDelete();

                // 1. إعادة ترصيد المخزون القديم لحساب الرصيد الحقيقي واستلام التشغيلات المتأثرة
                $affectedBatchIds = $this->stockService->clearDocumentMovements($sale->invoice_number);

                // الاحتفاظ بالقيد الحالي لتحديث أسطره بدلاً من حذف رأسه وإنشاء قيد جديد
                $existingEntry = $sale->journal_entry_id
                    ? JournalEntry::with('lines')->find($sale->journal_entry_id)
                    : null;
            }

            $items = $data['items'];
            $installmentsData = $data['installments'] ?? null;
            $targetStoreId = (int) ($data['store_id'] ?? $sale->store_id);
            $invoiceType = $data['invoice_type'] ?? $sale->invoice_type;

            if ($targetStatus === Sale::STATUS_CONFIRMED) {
                $this->assertConfirmedPaymentChannels($data, $sale);

                // 2. فحص المخزون المتاح بعد تفريغ الحركات القديمة (إن وجدت)
                $this->validateStockAvailability(
                    $items,
                    $targetStoreId,
                    $invoiceType,
                    $actorUserId ?? $sale->user_id,
                    $reusableBatchCaps
                );
            }

            unset($data['items'], $data['installments']);
            $data['status'] = $targetStatus;
            if (!$wasConfirmed && $targetStatus === Sale::STATUS_CONFIRMED) {
                $data['confirmed_by'] = $actorUserId ?? Auth::id() ?? $sale->user_id;
                $data['confirmed_at'] = now();
            }

            $data = array_merge($data, $this->resolveSalesRepresentativeCommission($data, $sale));
            $sale->update($data);

            $sale->items()->delete();

            $createdItemsMeta = [];
            foreach ($items as $item) {
                $itemUnit = ItemUnit::with(['unit', 'item.baseUnit'])
                    ->where('item_id', $item['item_id'])
                    ->where('id', $item['item_unit_id'])
                    ->firstOrFail();

                $saleItem = $sale->items()->create([
                    'item_id'         => $item['item_id'],
                    'item_unit_id'    => $itemUnit->id,
                    'item_batch_id'   => !empty($item['item_batch_id']) ? (int) $item['item_batch_id'] : null,
                    'batch_number'    => $item['batch_number'] ?? null,
                    'expiry_date'     => $item['expiry_date'] ?? null,
                    'quantity'        => $item['quantity'],
                    'unit_price'      => $item['unit_price'],
                    'price_type'      => $item['price_type'] ?? 'default',
                    'subtotal'        => $item['subtotal'],
                    'discount_amount' => $item['discount_amount'] ?? 0.00,
                    'grand_total'     => $item['grand_total'],
                ]);

                $createdItemsMeta[] = [
                    'sale_item'     => $saleItem,
                    'item_unit'     => $itemUnit,
                    'item_batch_id' => !empty($item['item_batch_id']) ? (int) $item['item_batch_id'] : null,
                    'batch_number'  => $item['batch_number'] ?? null,
                    'expiry_date'   => $item['expiry_date'] ?? null,
                ];
            }

            if ($targetStatus === Sale::STATUS_CONFIRMED) {
                $newlyTouchedBatchIds = $this->applyConfirmedEffects(
                    $sale,
                    $createdItemsMeta,
                    $installmentsData,
                    $existingEntry,
                    $reusableBatchCaps,
                    $oldParentId,
                    $oldInvoiceType
                );

                // التحقق المؤجل من عدم انخفاض رصيد أي تشغيلة تحت الصفر
                $this->batchService->assertBatchesNonNegative(
                    array_merge($affectedBatchIds, $newlyTouchedBatchIds)
                );
            }

            // مسح كاش الـ PDF القديم ليعاد توليد الفاتورة بالبيانات الجديدة فور فتحها
            $this->pdfService->clearPdfCache($sale);

            return $sale->load($this->saleDisplayRelations());
        });
    }

    /**
     * اعتماد وترحيل مسودة فاتورة مبيعات مباشرة (خصم المخزون + تخصيص الباتشات + توليد القيد المحاسبي)
     */
    public function confirmSale(Sale $sale, int $userId): Sale
    {
        $this->licenseService->ensureActiveLicense();

        return DB::transaction(function () use ($sale, $userId) {
            /** @var Sale $lockedSale */
            $lockedSale = Sale::with('items')
                ->lockForUpdate()
                ->findOrFail($sale->id);

            if ($lockedSale->isConfirmed()) {
                throw new Exception('هذه الفاتورة مؤكدة ومرحّلة مسبقاً.');
            }

            if ($lockedSale->items->isEmpty()) {
                throw new Exception('لا يمكن اعتماد فاتورة لا تحتوي على أي أصناف.');
            }

            $this->assertConfirmedPaymentChannels($lockedSale->toArray(), $lockedSale);

            $itemsPayload = [];
            $createdItemsMeta = [];
            $storeModel = Store::find((int) $lockedSale->store_id);
            $unitPolicy = app(StoreUnitPolicyService::class);

            foreach ($lockedSale->items as $index => $saleItem) {
                $rowNumber = $index + 1;
                if ((float) $saleItem->quantity <= 0) {
                    throw new Exception("السطر رقم ({$rowNumber}): لا يمكن اعتماد كمية صفر أو أقل.");
                }

                $itemUnit = ItemUnit::with(['unit', 'item.baseUnit', 'item.units.unit'])
                    ->where('item_id', $saleItem->item_id)
                    ->where('id', $saleItem->item_unit_id)
                    ->firstOrFail();

                if ($storeModel && $storeModel->wholesale_only && $itemUnit->item) {
                    $unitPolicy->assertAllowedUnitForStore($storeModel, $itemUnit->item, $itemUnit, "items.{$index}.item_unit_id");
                }

                $itemsPayload[] = [
                    'item_id'      => $saleItem->item_id,
                    'item_unit_id' => $saleItem->item_unit_id,
                    'quantity'     => (float) $saleItem->quantity,
                    'unit_price'   => (float) $saleItem->unit_price,
                ];

                $createdItemsMeta[] = [
                    'sale_item'     => $saleItem,
                    'item_unit'     => $itemUnit,
                    'item_batch_id' => $saleItem->item_batch_id ? (int) $saleItem->item_batch_id : null,
                    'batch_number'  => $saleItem->batch_number,
                    'expiry_date'   => $saleItem->expiry_date?->format('Y-m-d'),
                ];
            }

            $this->validateStockAvailability(
                $itemsPayload,
                (int) $lockedSale->store_id,
                $lockedSale->invoice_type,
                $userId
            );

            $commissionData = $this->resolveSalesRepresentativeCommission($lockedSale->toArray(), $lockedSale);

            $lockedSale->update(array_merge($commissionData, [
                'status'       => Sale::STATUS_CONFIRMED,
                'confirmed_by' => $userId,
                'confirmed_at' => now(),
            ]));

            $this->applyConfirmedEffects($lockedSale, $createdItemsMeta);

            $this->pdfService->clearPdfCache($lockedSale);

            return $lockedSale->load($this->saleDisplayRelations());
        });
    }

    /**
     * التحقق من توفر قنوات التحصيل المطلوبة (خزينة للنقدي / بنك للبطاقة) عند تأكيد الفاتورة
     */
    protected function assertConfirmedPaymentChannels(array $data, ?Sale $existingSale = null): void
    {
        $invoiceType = $data['invoice_type'] ?? ($existingSale?->invoice_type ?? 'sale');
        $paymentType = $data['payment_type'] ?? ($existingSale?->payment_type ?? 'cash');
        $grandTotal = round((float) ($data['grand_total'] ?? ($existingSale?->grand_total ?? 0)), 2);

        $hasCash = array_key_exists('cash_amount', $data) && $data['cash_amount'] !== null;
        $hasBank = array_key_exists('bank_amount', $data) && $data['bank_amount'] !== null;

        if ($invoiceType === 'sale' && ($hasCash || $hasBank)) {
            $cashAmount = round((float) ($data['cash_amount'] ?? 0), 2);
            $bankAmount = round((float) ($data['bank_amount'] ?? 0), 2);
        } else {
            $cashAmount = $paymentType === 'cash' ? $grandTotal : 0.0;
            $bankAmount = $paymentType === 'card' ? $grandTotal : 0.0;
        }

        $treasuryId = $data['treasury_id'] ?? $existingSale?->treasury_id;
        $bankId = $data['bank_id'] ?? $existingSale?->bank_id;

        if ($cashAmount > 0 && empty($treasuryId)) {
            throw ValidationException::withMessages([
                'treasury_id' => ['يجب تحديد الخزينة النقدية قبل اعتماد الفاتورة النقدية.'],
            ]);
        }

        if ($bankAmount > 0 && empty($bankId)) {
            throw ValidationException::withMessages([
                'bank_id' => ['يجب تحديد الحساب البنكي قبل اعتماد الفاتورة المدفوعة عبر الشبكة/البنك.'],
            ]);
        }
    }

    /**
     * تطبيق الآثار المخزنية والمالية والتشغيلات والأقساط لفاتورة مبيعات مؤكدة
     *
     * @param  array<int, array{sale_item: \App\Models\SaleItem, item_unit: ItemUnit, item_batch_id: int|null, batch_number: string|null, expiry_date: string|null}>  $createdItemsMeta
     * @param  array<int, float>  $reusableBatchCaps
     * @return array<int, int>
     */
    protected function applyConfirmedEffects(
        Sale $sale,
        array $createdItemsMeta,
        ?array $installmentsData = null,
        ?JournalEntry $existingEntry = null,
        array $reusableBatchCaps = [],
        ?int $oldParentId = null,
        ?string $oldInvoiceType = null
    ): array {
        $storeId = (int) $sale->store_id;
        $today = Carbon::today()->toDateString();

        $parentSale = null;
        $alreadyReturnedByBatch = [];
        if ($sale->invoice_type === 'return' && !empty($sale->parent_id)) {
            $parentSale = Sale::with('items.batchAllocations')->find($sale->parent_id);
            if ($parentSale) {
                $alreadyReturnedByBatch = $this->calculateReturnedBaseByBatch((int) $sale->parent_id, (int) $sale->id);
            }
        }

        $remainingReusableCaps = $reusableBatchCaps;
        $newlyTouchedBatchIds = [];

        foreach ($createdItemsMeta as $meta) {
            /** @var \App\Models\SaleItem $saleItem */
            $saleItem = $meta['sale_item'];
            /** @var ItemUnit $itemUnit */
            $itemUnit = $meta['item_unit'];

            $quantity = (float) $saleItem->quantity;
            $unitFactor = (float) $itemUnit->conversion_factor;
            $baseQuantity = round($quantity * $unitFactor, 4);
            $unitName = $itemUnit->unit->name ?? 'حبة';

            // 1. الأصناف التجميعية
            if ($itemUnit->item && $itemUnit->item->is_composite) {
                $components = ItemComponent::where('parent_item_id', $itemUnit->item_id)->get();

                foreach ($components as $component) {
                    $childItem = Item::find($component->child_item_id);
                    if (!$childItem) {
                        continue;
                    }

                    $childBaseUnit = ItemUnit::with('unit')
                        ->where('item_id', $childItem->id)
                        ->where('unit_id', $childItem->base_unit_id)
                        ->first();

                    if (!$childBaseUnit) {
                        continue;
                    }

                    $componentQtyCalculated = $quantity * $unitFactor * (float) $component->quantity;
                    $qty = $sale->invoice_type === 'sale' ? -$componentQtyCalculated : $componentQtyCalculated;
                    $childUnitName = $childBaseUnit->unit->name ?? 'حبة';

                    $this->stockService->recordMovement(
                        $childItem->id,
                        $sale->store_id,
                        $childBaseUnit->id,
                        $sale->invoice_type === 'sale' ? 'sales' : 'adjustment',
                        $sale->invoice_number,
                        $childUnitName,
                        $qty,
                        1.0,
                        (float) $childBaseUnit->cost,
                        $sale->notes
                    );
                }
            } elseif ($itemUnit->item && $itemUnit->item->usesBatchTracking()) {
                // 2. الأصناف الخاضعة لنظام التشغيلات وتواريخ الصلاحية (Batch & FEFO)
                $preferredBatchId = $meta['item_batch_id'] ?? null;

                if ($sale->invoice_type === 'sale') {
                    $allocations = $this->batchService->allocateForSale(
                        (int) $saleItem->item_id,
                        $storeId,
                        $baseQuantity,
                        $preferredBatchId,
                        $today,
                        $remainingReusableCaps
                    );

                    foreach ($allocations as $alloc) {
                        $bId = (int) $alloc['batch']->id;
                        $newlyTouchedBatchIds[] = $bId;
                        if (isset($remainingReusableCaps[$bId])) {
                            $remainingReusableCaps[$bId] = max(0.0, round($remainingReusableCaps[$bId] - (float) $alloc['base_quantity'], 4));
                        }
                    }
                } else {
                    $allocations = $this->batchService->allocateForSaleReturn(
                        (int) $saleItem->item_id,
                        $storeId,
                        $baseQuantity,
                        $parentSale,
                        $preferredBatchId,
                        $meta['batch_number'] ?? null,
                        $meta['expiry_date'] ?? null,
                        $alreadyReturnedByBatch
                    );

                    foreach ($allocations as $alloc) {
                        $bId = (int) $alloc['batch']->id;
                        $newlyTouchedBatchIds[] = $bId;
                        $alreadyReturnedByBatch[$bId] = ($alreadyReturnedByBatch[$bId] ?? 0.0) + (float) $alloc['base_quantity'];
                    }
                }

                $this->persistSaleItemBatchAllocations(
                    $sale,
                    $saleItem,
                    $itemUnit,
                    $allocations,
                    (float) $saleItem->unit_price
                );
            } else {
                // 3. الأصناف العادية غير الخاضعة للباتش
                $qty = $sale->invoice_type === 'sale' ? -$quantity : $quantity;

                $this->stockService->recordMovement(
                    $saleItem->item_id,
                    $sale->store_id,
                    $itemUnit->id,
                    $sale->invoice_type === 'sale' ? 'sales' : 'adjustment',
                    $sale->invoice_number,
                    $unitName,
                    $qty,
                    $unitFactor,
                    (float) $saleItem->unit_price,
                    $sale->notes
                );
            }
        }

        $journalEntry = $this->generateJournalEntry($sale, $existingEntry);
        $sale->update(['journal_entry_id' => $journalEntry->id]);

        // مزامنة جدول الأقساط أو إعادة احتساب أثر المرتجع الآجل
        if ($sale->invoice_type === 'sale') {
            $this->installmentService->syncSaleInstallments($sale, $installmentsData);
        } else {
            if ($oldInvoiceType === 'return' && $oldParentId && $oldParentId !== (int) $sale->parent_id) {
                $oldParentSale = Sale::find($oldParentId);
                if ($oldParentSale) {
                    $this->installmentService->recalculateSaleReturnsOnInstallments($oldParentSale);
                }
            }
            if (!empty($sale->parent_id)) {
                $targetParentSale = $parentSale ?? Sale::find($sale->parent_id);
                if ($targetParentSale) {
                    $this->installmentService->recalculateSaleReturnsOnInstallments($targetParentSale);
                }
            }
        }

        return $newlyTouchedBatchIds;
    }

    /**
     * قائمة العلاقات المعتمدة لتحميل تفاصيل الفاتورة بعد الإنشاء أو التحديث أو الاعتماد
     *
     * @return array<int, string>
     */
    protected function saleDisplayRelations(): array
    {
        $relations = ['items.itemUnit.unit', 'salesRepresentative', 'collectionRepresentative', 'confirmer'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
            $relations[] = 'items.batchAllocations';
        }
        if (Setting::get('sales_enable_installments', false)) {
            $relations[] = 'installments';
        }

        return $relations;
    }

    /**
     * حذف أرشيفي لفاتورة المبيعات مع تصفية أثرها المخزني والمالي (للفواتير المؤكدة فقط)
     */
    public function deleteSale(Sale $sale): void
    {
        // فحص صلاحية الترخيص ومنع الحذف أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        DB::transaction(function () use ($sale) {
            $parentIdForReturn = null;

            if ($sale->isConfirmed()) {
                // منع حذف فاتورة مبيعات خاضعة للتشغيلات إذا كان عليها مرتجع قائم لتجنب توليد أرصدة وهمية
                $this->assertBatchTrackedSaleHasNoActiveReturns($sale, 'حذف');

                // منع حذف فاتورة مبيعات إذا كانت أقساطها مرتبطة بسندات قبض قائمة، وتنظيف الأقساط غير المسدّدة
                if ($sale->invoice_type === 'sale') {
                    $this->installmentService->assertSaleCanBeDeletedAndCleanup($sale);
                }

                $parentIdForReturn = ($sale->invoice_type === 'return' && !empty($sale->parent_id))
                    ? (int) $sale->parent_id
                    : null;

                // منع حذف مرتجع مبيعات أعاد كميات إلى تشغيلة تم بيعها أو صرفها لاحقاً
                $this->batchService->assertDocumentBatchesCanReverse($sale->invoice_number);

                SaleItemBatch::where('sale_id', $sale->id)->delete();

                $this->stockService->clearDocumentMovements($sale->invoice_number);

                if ($sale->journal_entry_id) {
                    $oldEntry = JournalEntry::find($sale->journal_entry_id);
                    if ($oldEntry) {
                        $this->journalService->deleteEntry($oldEntry);
                    }
                }
            }

            // مسح ملف الـ PDF من السيرفر عند الحذف
            $this->pdfService->clearPdfCache($sale);

            $sale->delete();

            // إعادة احتساب أقساط الفاتورة الأم في حال حذف مرتجع مبيعات مؤكد كان مرتبطاً بها
            if ($parentIdForReturn) {
                $parentSale = Sale::find($parentIdForReturn);
                if ($parentSale) {
                    $this->installmentService->recalculateSaleReturnsOnInstallments($parentSale);
                }
            }
        });
    }

    /**
     * منع تعديل أو حذف فاتورة مبيعات خاضعة للتشغيلات طالما يوجد عليها مرتجعات قائمة
     * لحماية تطابق أرصدة التشغيلات ومنع توليد أرصدة وهمية، دون المساس بفواتير العملاء القدامى.
     */
    protected function assertBatchTrackedSaleHasNoActiveReturns(Sale $sale, string $actionLabel): void
    {
        if ($sale->invoice_type !== 'sale') {
            return;
        }

        $hasBatchAllocations = SaleItemBatch::where('sale_id', $sale->id)->exists();
        if (!$hasBatchAllocations) {
            return;
        }

        $hasActiveReturns = Sale::where('parent_id', $sale->id)
            ->where('invoice_type', 'return')
            ->where('status', Sale::STATUS_CONFIRMED)
            ->exists();

        if ($hasActiveReturns) {
            throw ValidationException::withMessages([
                'sale' => [
                    "لا يمكن {$actionLabel} فاتورة المبيعات ({$sale->invoice_number}) لأنها تحتوي على تشغيلات (Batches) ومرتبط بها مرتجع مبيعات قائم؛ يرجى حذف مستند المرتجع أولاً لضمان دقة أرصدة التشغيلات."
                ],
            ]);
        }
    }

    /**
     * حفظ تخصيصات التشغيلات لسطر المبيعات أو المرتجع وتسجيل الحركات المخزنية لكل تشغيلة بدقة
     *
     * @param  array<int, array{batch: ItemBatch, base_quantity: float}>  $allocations
     */
    protected function persistSaleItemBatchAllocations(
        Sale $sale,
        \App\Models\SaleItem $saleItem,
        ItemUnit $itemUnit,
        array $allocations,
        float $unitPrice
    ): void {
        if (empty($allocations)) {
            return;
        }

        $unitFactor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
        $unitName = $itemUnit->unit->name ?? 'حبة';
        $baseUnitName = $itemUnit->item?->baseUnit?->name ?? $unitName;
        $isSale = $sale->invoice_type === 'sale';
        $movementType = $isSale ? 'sales' : 'adjustment';

        foreach ($allocations as $alloc) {
            /** @var ItemBatch $batch */
            $batch = $alloc['batch'];
            $allocBaseQty = round((float) $alloc['base_quantity'], 4);
            $allocUnitQty = round($allocBaseQty / $unitFactor, 4);

            $saleItem->batchAllocations()->create([
                'sale_id'       => $sale->id,
                'item_batch_id' => $batch->id,
                'batch_number'  => $batch->batch_number,
                'expiry_date'   => $batch->expiry_date?->format('Y-m-d'),
                'quantity'      => $allocUnitQty,
                'unit_factor'   => $unitFactor,
                'base_quantity' => $allocBaseQty,
            ]);

            // ضمان عدم وجود أي فرق كسري عند التحويل بين الوحدات الكبرى والصغرى
            $reconstructedBase = round($allocUnitQty * $unitFactor, 4);
            if (abs($reconstructedBase - $allocBaseQty) <= 0.00001) {
                $movementQty = $isSale ? -$allocUnitQty : $allocUnitQty;
                $movementFactor = $unitFactor;
                $movementUnitName = $unitName;
                $movementCostPrice = $unitPrice;
            } else {
                $movementQty = $isSale ? -$allocBaseQty : $allocBaseQty;
                $movementFactor = 1.0;
                $movementUnitName = $baseUnitName;
                $movementCostPrice = round($unitPrice / $unitFactor, 4);
            }

            $this->stockService->recordMovement(
                (int) $saleItem->item_id,
                (int) $sale->store_id,
                (int) $itemUnit->id,
                $movementType,
                $sale->invoice_number,
                $movementUnitName,
                $movementQty,
                $movementFactor,
                $movementCostPrice,
                $sale->notes,
                null,
                $batch->id
            );
        }

        $firstBatch = $allocations[0]['batch'];
        $saleItem->update([
            'item_batch_id' => count($allocations) === 1 ? $firstBatch->id : null,
            'batch_number'  => $firstBatch->batch_number,
            'expiry_date'   => $firstBatch->expiry_date?->format('Y-m-d'),
        ]);
    }

    /**
     * احتساب مجموع الكميات الأساسية المرتجعة مسبقاً لكل تشغيلة في فاتورة مبيعات مرجعية
     *
     * @return array<int, float>
     */
    protected function calculateReturnedBaseByBatch(int $parentSaleId, ?int $excludeSaleId = null): array
    {
        $query = Sale::where('parent_id', $parentSaleId)
            ->where('invoice_type', 'return')
            ->where('status', Sale::STATUS_CONFIRMED)
            ->with('items.batchAllocations');

        if ($excludeSaleId !== null) {
            $query->where('id', '!=', $excludeSaleId);
        }

        $returnedByBatch = [];
        foreach ($query->get() as $prevReturn) {
            foreach ($prevReturn->items as $rItem) {
                foreach ($rItem->batchAllocations as $alloc) {
                    $bId = (int) $alloc->item_batch_id;
                    $returnedByBatch[$bId] = ($returnedByBatch[$bId] ?? 0.0) + (float) $alloc->base_quantity;
                }
            }
        }

        return $returnedByBatch;
    }

    /**
     * استنتاج مندوب البيع ومندوب التحصيل الفوري واحتساب لقطتي عمولة عمل الفاتورة وعمولة التحصيل
     * (تُعطّل بالكامل إذا كان نظام المناديب مغلقاً لضمان عزل العملاء القدامى)
     *
     * @return array{
     *     sales_representative_id: int|null,
     *     sales_commission_rate: float|null,
     *     sales_commission_amount: float,
     *     collection_representative_id: int|null,
     *     commission_rate: float|null,
     *     commission_amount: float
     * }
     */
    protected function resolveSalesRepresentativeCommission(array $saleData, ?Sale $existingSale = null): array
    {
        if (!Setting::get('sales_enable_representatives', false)) {
            if ($existingSale !== null) {
                return [
                    'sales_representative_id'      => $existingSale->sales_representative_id,
                    'sales_commission_rate'        => $existingSale->sales_commission_rate,
                    'sales_commission_amount'      => (float) ($existingSale->sales_commission_amount ?? 0.00),
                    'collection_representative_id' => $existingSale->collection_representative_id,
                    'commission_rate'              => $existingSale->commission_rate,
                    'commission_amount'            => (float) ($existingSale->commission_amount ?? 0.00),
                ];
            }

            return [
                'sales_representative_id'      => null,
                'sales_commission_rate'        => null,
                'sales_commission_amount'      => 0.00,
                'collection_representative_id' => null,
                'commission_rate'              => null,
                'commission_amount'            => 0.00,
            ];
        }

        $invoiceType = $saleData['invoice_type'] ?? ($existingSale?->invoice_type ?? 'sale');
        $parentId = $saleData['parent_id'] ?? $existingSale?->parent_id;
        $customerId = $saleData['customer_id'] ?? $existingSale?->customer_id;

        $parentSale = ($invoiceType === 'return' && !empty($parentId))
            ? Sale::find($parentId)
            : null;

        $grandTotal = round((float) ($saleData['grand_total'] ?? ($existingSale?->grand_total ?? 0)), 2);
        $paymentType = $saleData['payment_type'] ?? ($existingSale?->payment_type ?? 'cash');

        if ($invoiceType === 'sale') {
            $hasCash = array_key_exists('cash_amount', $saleData) && $saleData['cash_amount'] !== null;
            $hasBank = array_key_exists('bank_amount', $saleData) && $saleData['bank_amount'] !== null;

            if ($hasCash || $hasBank) {
                $collectedAmount = round((float) ($saleData['cash_amount'] ?? 0) + (float) ($saleData['bank_amount'] ?? 0), 2);
            } else {
                $collectedAmount = in_array($paymentType, ['cash', 'card'], true) ? $grandTotal : 0.0;
            }
        } else {
            // في المرتجع: تُعكس عمولة التحصيل فقط على الجزء المسترد نقداً أو بنكياً للعميل
            $collectedAmount = in_array($paymentType, ['cash', 'card'], true) ? $grandTotal : 0.0;
        }

        // 1. تحديد مندوب إصدار الفاتورة واحتساب عمولة البيع على صافي الفاتورة (grand_total)
        if (array_key_exists('sales_representative_id', $saleData)) {
            $salesRepId = !empty($saleData['sales_representative_id']) ? (int) $saleData['sales_representative_id'] : null;
        } elseif ($existingSale !== null) {
            $salesRepId = $existingSale->sales_representative_id;
        } elseif ($parentSale && $parentSale->sales_representative_id) {
            $salesRepId = (int) $parentSale->sales_representative_id;
        } else {
            $salesRepId = $customerId ? Customer::whereKey($customerId)->value('sales_representative_id') : null;
            $salesRepId = $salesRepId ? (int) $salesRepId : null;
        }

        $salesRep = $salesRepId ? SalesRepresentative::withTrashed()->find($salesRepId) : null;
        if (!$salesRep) {
            $salesRepId = null;
        }

        $salesRate = null;
        $salesCommissionAmount = 0.00;

        if ($salesRepId !== null && $salesRep) {
            if ($existingSale !== null && (int) $existingSale->sales_representative_id === $salesRepId) {
                if ($existingSale->sales_commission_rate !== null) {
                    $salesRate = (float) $existingSale->sales_commission_rate;
                } elseif ($existingSale->isConfirmed()) {
                    // فاتورة مؤكدة قديمة قبل تطبيق عمولة البيع: نحافظ على عدم فرض عمولة بيع بأثر رجعي
                    $salesRate = 0.00;
                } else {
                    $salesRate = (float) ($salesRep->sales_commission_rate ?? 0.00);
                }
            } elseif ($parentSale !== null && (int) $parentSale->sales_representative_id === $salesRepId) {
                // في المرتجع: نلتزم بلقطة نسبة البيع في الفاتورة الأصلية (وإذا كانت قديمة بدون عمولة بيع فتكون 0)
                $salesRate = $parentSale->sales_commission_rate !== null
                    ? (float) $parentSale->sales_commission_rate
                    : 0.00;
            } else {
                $salesRate = (float) ($salesRep->sales_commission_rate ?? 0.00);
            }

            $salesRate = round($salesRate, 2);
            $salesCommissionAmount = ($salesRate > 0 && $grandTotal > 0)
                ? round($grandTotal * ($salesRate / 100), 2)
                : 0.00;
        }

        // 2. تحديد مندوب التحصيل الفوري واحتساب عمولة التحصيل على المبلغ المحصّل فعلياً داخل الفاتورة فقط
        $collectionRepId = null;
        $collectionRate = null;
        $collectionCommissionAmount = 0.00;

        if ($collectedAmount > 0) {
            if (array_key_exists('collection_representative_id', $saleData)) {
                $collectionRepId = !empty($saleData['collection_representative_id'])
                    ? (int) $saleData['collection_representative_id']
                    : null;
            } elseif ($existingSale !== null) {
                if ($existingSale->collection_representative_id !== null) {
                    if (
                        (int) $existingSale->collection_representative_id === (int) $existingSale->sales_representative_id
                        && $salesRepId !== (int) $existingSale->sales_representative_id
                    ) {
                        $collectionRepId = $salesRepId;
                    } else {
                        $collectionRepId = (int) $existingSale->collection_representative_id;
                    }
                } else {
                    $collectionRepId = $salesRepId;
                }
            } elseif ($parentSale !== null) {
                $parentCollectorId = $parentSale->collection_representative_id ?? $parentSale->sales_representative_id;
                $collectionRepId = $parentCollectorId ? (int) $parentCollectorId : null;
            } else {
                $collectionRepId = $salesRepId;
            }

            $collectorRep = $collectionRepId ? SalesRepresentative::withTrashed()->find($collectionRepId) : null;
            if (!$collectorRep) {
                $collectionRepId = null;
            }

            if ($collectionRepId !== null && $collectorRep) {
                $existingCollectorId = $existingSale
                    ? ($existingSale->collection_representative_id ?? $existingSale->sales_representative_id)
                    : null;
                $parentCollectorId = $parentSale
                    ? ($parentSale->collection_representative_id ?? $parentSale->sales_representative_id)
                    : null;

                if ($existingSale !== null && (int) $existingCollectorId === $collectionRepId && $existingSale->commission_rate !== null) {
                    $collectionRate = (float) $existingSale->commission_rate;
                } elseif ($parentSale !== null && (int) $parentCollectorId === $collectionRepId && $parentSale->commission_rate !== null) {
                    $collectionRate = (float) $parentSale->commission_rate;
                } else {
                    $collectionRate = (float) ($collectorRep->commission_rate ?? 0.00);
                }

                $collectionRate = round($collectionRate, 2);
                $collectionCommissionAmount = ($collectionRate > 0 && $collectedAmount > 0)
                    ? round($collectedAmount * ($collectionRate / 100), 2)
                    : 0.00;
            }
        }

        return [
            'sales_representative_id'      => $salesRepId,
            'sales_commission_rate'        => $salesRate,
            'sales_commission_amount'      => $salesCommissionAmount,
            'collection_representative_id' => $collectionRepId,
            'commission_rate'              => $collectionRate,
            'commission_amount'            => $collectionCommissionAmount,
        ];
    }

    /**
     * توليد القيد المحاسبي المزدوج وتصعيد حساب تكلفة المكونات المباعة بدقة
     */
    private function generateJournalEntry(Sale $sale, ?JournalEntry $existingEntry = null): JournalEntry
    {
        $lines = [];

        $treasuryAccount  = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $bankAccount      = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $customerAccount  = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $incomeAccount    = Account::where('code', Account::CODE_INCOME)->firstOrFail();
        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $cogsAccount      = Account::where('code', Account::CODE_COGS)->firstOrFail();

        $totalInvoiceCost = 0.00;
        foreach ($sale->items()->with(['item', 'itemUnit', 'batchAllocations.batch'])->get() as $saleItem) {
            $unitFactor = (float) ($saleItem->itemUnit->conversion_factor ?? 1.00);
            $costQuantity = (float) $saleItem->quantity;
            $baseQuantity = $costQuantity * $unitFactor;

            if ($saleItem->item && $saleItem->item->is_composite) {
                $components = ItemComponent::where('parent_item_id', $saleItem->item_id)->get();

                foreach ($components as $component) {
                    $childItem = Item::find($component->child_item_id);
                    if (!$childItem) continue;

                    $childBaseUnit = ItemUnit::where('item_id', $childItem->id)
                        ->where('unit_id', $childItem->base_unit_id)
                        ->first();

                    $childCost = $childBaseUnit ? (float) $childBaseUnit->cost : 0.00;
                    $childBaseQtyConsumed = $baseQuantity * (float) $component->quantity;
                    $totalInvoiceCost += ($childBaseQtyConsumed * $childCost);
                }
            } elseif (
                $saleItem->item
                && $saleItem->item->usesBatchTracking()
                && $saleItem->batchAllocations->isNotEmpty()
            ) {
                $baseUnitRow = ItemUnit::where('item_id', $saleItem->item_id)
                    ->where('unit_id', $saleItem->item->base_unit_id)
                    ->first();
                $fallbackBaseCost = $baseUnitRow ? (float) $baseUnitRow->cost : 0.00;

                foreach ($saleItem->batchAllocations as $allocation) {
                    $batchUnitCost = $allocation->batch && (float) $allocation->batch->unit_cost > 0
                        ? (float) $allocation->batch->unit_cost
                        : $fallbackBaseCost;
                    $totalInvoiceCost += ((float) $allocation->base_quantity * $batchUnitCost);
                }
            } else {
                $baseUnitRow = ItemUnit::where('item_id', $saleItem->item_id)
                    ->where('unit_id', $saleItem->item->base_unit_id)
                    ->first();

                $itemUnitCost = $baseUnitRow ? (float) $baseUnitRow->cost : 0.00;
                $totalInvoiceCost += ($baseQuantity * $itemUnitCost);
            }
        }
        $totalInvoiceCost = round($totalInvoiceCost, 2);

        if ($sale->invoice_type === 'sale') {
            $invoiceTotal = (float) $sale->grand_total;

            if ($sale->cash_amount !== null || $sale->bank_amount !== null) {
                $cashAmount = round((float) ($sale->cash_amount ?? 0), 2);
                $bankAmount = round((float) ($sale->bank_amount ?? 0), 2);
                $customerAmount = round(max(0.0, $invoiceTotal - $cashAmount - $bankAmount), 2);
            } else {
                $cashAmount = $sale->payment_type === 'cash' ? $invoiceTotal : 0.0;
                $bankAmount = $sale->payment_type === 'card' ? $invoiceTotal : 0.0;
                $customerAmount = $sale->payment_type === 'credit' ? $invoiceTotal : 0.0;
            }

            if ($cashAmount > 0) {
                $lines[] = [
                    'account_id'      => $treasuryAccount->id,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $sale->treasury_id,
                    'debit'           => $cashAmount,
                    'credit'          => 0.00,
                    'line_notes'      => 'تحصيل نقدي لقيمة مبيعات بموجب فاتورة رقم: ' . $sale->invoice_number,
                ];
            }

            if ($bankAmount > 0) {
                $lines[] = [
                    'account_id'      => $bankAccount->id,
                    'sub_ledger_type' => Bank::class,
                    'sub_ledger_id'   => $sale->bank_id,
                    'debit'           => $bankAmount,
                    'credit'          => 0.00,
                    'line_notes'      => 'تحصيل بنكي/شبكة لقيمة مبيعات بموجب فاتورة رقم: ' . $sale->invoice_number,
                ];
            }

            if ($customerAmount > 0) {
                $lines[] = [
                    'account_id'      => $customerAccount->id,
                    'sub_ledger_type' => Customer::class,
                    'sub_ledger_id'   => $sale->customer_id,
                    'debit'           => $customerAmount,
                    'credit'          => 0.00,
                    'line_notes'      => 'مديونية عميل بموجب فاتورة مبيعات رقم: ' . $sale->invoice_number,
                ];
            }

            $lines[] = [
                'account_id'      => $incomeAccount->id,
                'cost_center_id'  => $sale->cost_center_id,
                'sub_ledger_type' => null,
                'sub_ledger_id'   => null,
                'debit'           => 0.00,
                'credit'          => $sale->grand_total,
                'line_notes'      => 'إثبات إيراد مبيعات بموجب فاتورة رقم: ' . $sale->invoice_number,
            ];

            if ($totalInvoiceCost > 0) {
                $lines[] = [
                    'account_id'      => $cogsAccount->id,
                    'cost_center_id'  => $sale->cost_center_id,
                    'sub_ledger_type' => null,
                    'sub_ledger_id'   => null,
                    'debit'           => $totalInvoiceCost,
                    'credit'          => 0.00,
                    'line_notes'      => 'إثبات تكلفة البضاعة المباعة التلقائي لفاتورة رقم: ' . $sale->invoice_number,
                ];
                $lines[] = [
                    'account_id'      => $inventoryAccount->id,
                    'sub_ledger_type' => Store::class,
                    'sub_ledger_id'   => $sale->store_id,
                    'debit'           => 0.00,
                    'credit'          => $totalInvoiceCost,
                    'line_notes'      => 'تخفيض قيمة المستودعات بالبضاعة المباعة بموجب فاتورة رقم: ' . $sale->invoice_number,
                ];
            }

            $salesCommissionAmount = round((float) ($sale->sales_commission_amount ?? 0), 2);
            $collectionCommissionAmount = round((float) ($sale->commission_amount ?? 0), 2);
            $collectorRepId = $sale->collection_representative_id ?? $sale->sales_representative_id;

            $hasSalesCommission = $sale->sales_representative_id && $salesCommissionAmount > 0;
            $hasCollectionCommission = $collectorRepId && $collectionCommissionAmount > 0;

            if ($hasSalesCommission || $hasCollectionCommission) {
                $repLedgerAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
                $repExpenseAccount = Account::where('code', Account::CODE_SALES_REP_COMMISSIONS)->firstOrFail();

                if ($hasSalesCommission) {
                    $lines[] = [
                        'account_id'      => $repExpenseAccount->id,
                        'cost_center_id'  => $sale->cost_center_id,
                        'sub_ledger_type' => null,
                        'sub_ledger_id'   => null,
                        'debit'           => $salesCommissionAmount,
                        'credit'          => 0.00,
                        'line_notes'      => 'مصروف عمولة بيع (إصدار فاتورة) مندوب مبيعات لفاتورة رقم: ' . $sale->invoice_number,
                    ];
                    $lines[] = [
                        'account_id'      => $repLedgerAccount->id,
                        'sub_ledger_type' => SalesRepresentative::class,
                        'sub_ledger_id'   => $sale->sales_representative_id,
                        'debit'           => 0.00,
                        'credit'          => $salesCommissionAmount,
                        'line_notes'      => 'استحقاق عمولة بيع بموجب فاتورة مبيعات رقم: ' . $sale->invoice_number,
                    ];
                }

                if ($hasCollectionCommission) {
                    $lines[] = [
                        'account_id'      => $repExpenseAccount->id,
                        'cost_center_id'  => $sale->cost_center_id,
                        'sub_ledger_type' => null,
                        'sub_ledger_id'   => null,
                        'debit'           => $collectionCommissionAmount,
                        'credit'          => 0.00,
                        'line_notes'      => 'مصروف عمولة تحصيل مندوب مبيعات لفاتورة رقم: ' . $sale->invoice_number,
                    ];
                    $lines[] = [
                        'account_id'      => $repLedgerAccount->id,
                        'sub_ledger_type' => SalesRepresentative::class,
                        'sub_ledger_id'   => $collectorRepId,
                        'debit'           => 0.00,
                        'credit'          => $collectionCommissionAmount,
                        'line_notes'      => 'استحقاق عمولة تحصيل بموجب فاتورة مبيعات رقم: ' . $sale->invoice_number,
                    ];
                }
            }
        } else {
            $lines[] = [
                'account_id'      => $incomeAccount->id,
                'cost_center_id'  => $sale->cost_center_id,
                'sub_ledger_type' => null,
                'sub_ledger_id'   => null,
                'debit'           => $sale->grand_total,
                'credit'          => 0.00,
                'line_notes'      => 'تخفيض إيرادات بموجب مرتجع مبيعات رقم: ' . $sale->invoice_number,
            ];

            if ($sale->payment_type === 'cash') {
                $lines[] = [
                    'account_id'      => $treasuryAccount->id,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $sale->treasury_id,
                    'debit'           => 0.00,
                    'credit'          => $sale->grand_total,
                    'line_notes'      => 'رد مبلغ نقدي لعميل بموجب مرتجع رقم: ' . $sale->invoice_number,
                ];
            } elseif ($sale->payment_type === 'card') {
                $lines[] = [
                    'account_id'      => $bankAccount->id,
                    'sub_ledger_type' => Bank::class,
                    'sub_ledger_id'   => $sale->bank_id,
                    'debit'           => 0.00,
                    'credit'          => $sale->grand_total,
                    'line_notes'      => 'رد عبر الحساب البنكي/الشبكة لعميل بموجب مرتجع رقم: ' . $sale->invoice_number,
                ];
            } else {
                $lines[] = [
                    'account_id'      => $customerAccount->id,
                    'sub_ledger_type' => Customer::class,
                    'sub_ledger_id'   => $sale->customer_id,
                    'debit'           => 0.00,
                    'credit'          => $sale->grand_total,
                    'line_notes'      => 'تخفيض مديونية عميل بموجب مرتجع مبيعات رقم: ' . $sale->invoice_number,
                ];
            }

            if ($totalInvoiceCost > 0) {
                $lines[] = [
                    'account_id'      => $inventoryAccount->id,
                    'sub_ledger_type' => Store::class,
                    'sub_ledger_id'   => $sale->store_id,
                    'debit'           => $totalInvoiceCost,
                    'credit'          => 0.00,
                    'line_notes'      => 'إعادة إدخال قيمة البضاعة المرتجعة للمستودعات بموجب مستند رقم: ' . $sale->invoice_number,
                ];
                $lines[] = [
                    'account_id'      => $cogsAccount->id,
                    'cost_center_id'  => $sale->cost_center_id,
                    'sub_ledger_type' => null,
                    'sub_ledger_id'   => null,
                    'debit'           => 0.00,
                    'credit'          => $totalInvoiceCost,
                    'line_notes'      => 'تخفيض مصروف تكلفة البضاعة المباعة بالمرتجع رقم: ' . $sale->invoice_number,
                ];
            }

            $salesCommissionAmount = round((float) ($sale->sales_commission_amount ?? 0), 2);
            $collectionCommissionAmount = round((float) ($sale->commission_amount ?? 0), 2);
            $collectorRepId = $sale->collection_representative_id ?? $sale->sales_representative_id;

            $hasSalesCommission = $sale->sales_representative_id && $salesCommissionAmount > 0;
            $hasCollectionCommission = $collectorRepId && $collectionCommissionAmount > 0;

            if ($hasSalesCommission || $hasCollectionCommission) {
                $repLedgerAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
                $repExpenseAccount = Account::where('code', Account::CODE_SALES_REP_COMMISSIONS)->firstOrFail();

                if ($hasSalesCommission) {
                    $lines[] = [
                        'account_id'      => $repLedgerAccount->id,
                        'sub_ledger_type' => SalesRepresentative::class,
                        'sub_ledger_id'   => $sale->sales_representative_id,
                        'debit'           => $salesCommissionAmount,
                        'credit'          => 0.00,
                        'line_notes'      => 'عكس عمولة بيع بموجب مرتجع مبيعات رقم: ' . $sale->invoice_number,
                    ];
                    $lines[] = [
                        'account_id'      => $repExpenseAccount->id,
                        'cost_center_id'  => $sale->cost_center_id,
                        'sub_ledger_type' => null,
                        'sub_ledger_id'   => null,
                        'debit'           => 0.00,
                        'credit'          => $salesCommissionAmount,
                        'line_notes'      => 'تخفيض مصروف عمولة بيع بموجب مرتجع مبيعات رقم: ' . $sale->invoice_number,
                    ];
                }

                if ($hasCollectionCommission) {
                    $lines[] = [
                        'account_id'      => $repLedgerAccount->id,
                        'sub_ledger_type' => SalesRepresentative::class,
                        'sub_ledger_id'   => $collectorRepId,
                        'debit'           => $collectionCommissionAmount,
                        'credit'          => 0.00,
                        'line_notes'      => 'عكس عمولة تحصيل بموجب مرتجع مبيعات نقدي/بنكي رقم: ' . $sale->invoice_number,
                    ];
                    $lines[] = [
                        'account_id'      => $repExpenseAccount->id,
                        'cost_center_id'  => $sale->cost_center_id,
                        'sub_ledger_type' => null,
                        'sub_ledger_id'   => null,
                        'debit'           => 0.00,
                        'credit'          => $collectionCommissionAmount,
                        'line_notes'      => 'تخفيض مصروف عمولات مناديب المبيعات بموجب مرتجع رقم: ' . $sale->invoice_number,
                    ];
                }
            }
        }

        $entryData = [
            'entry_number' => $sale->invoice_number,
            'entry_date'   => Carbon::parse($sale->invoice_date)->format('Y-m-d'),
            'type'         => 'journal',
            'notes'        => $sale->notes ?? 'قيد تلقائي مزدوج ناتج عن حركة مبيعات كاشير المحدثة',
            'user_id'      => $sale->user_id,
            'lines'        => $lines
        ];

        if ($existingEntry) {
            return $this->journalService->updateEntry($existingEntry, $entryData, true);
        }

        return $this->journalService->createEntry($entryData);
    }

    /**
     * التبديل الذري للصنف مع تفكيك المكونات التجميعية
     */
    public function swapRawMaterials(Sale $sale, array $itemsData, string $productionStatus): Sale
    {
        // فحص صلاحية الترخيص ومنع استبدال الخامات أثناء وضع القراءة فقط
        $this->licenseService->ensureActiveLicense();

        if ($sale->isDraft()) {
            throw ValidationException::withMessages([
                'sale' => ['لا يمكن تبديل خامات فاتورة في وضع المسودة؛ يرجى تعديل المسودة أو اعتمادها أولاً.'],
            ]);
        }

        if (Setting::get('inventory_enable_batches', false)) {
            $sale->loadMissing('items.item');
            foreach ($sale->items as $existingSaleItem) {
                if ($existingSaleItem->item && $existingSaleItem->item->usesBatchTracking()) {
                    throw ValidationException::withMessages([
                        'items' => ['لا يمكن استخدام تبديل الخامات على فاتورة تحتوي أصنافاً خاضعة لنظام التشغيلات؛ يرجى تعديل الفاتورة مباشرة.'],
                    ]);
                }
            }
        }

        return DB::transaction(function () use ($sale, $itemsData, $productionStatus) {
            $this->stockService->clearDocumentMovements($sale->invoice_number);

            if ($sale->journal_entry_id) {
                $oldEntry = JournalEntry::find($sale->journal_entry_id);
                if ($oldEntry) {
                    $this->journalService->deleteEntry($oldEntry);
                    $oldEntry->forceDelete();
                }
            }

            foreach ($itemsData as $swapItem) {
                $saleItem = $sale->items()->find($swapItem['sale_item_id']);

                if ($saleItem) {
                    $oldItemUnit = DB::table('item_units')->where('id', $saleItem->item_unit_id)->first();

                    if ($oldItemUnit) {
                        $newItemUnit = DB::table('item_units')
                            ->where('item_id', $swapItem['item_id'])
                            ->where('unit_id', $oldItemUnit->unit_id)
                            ->first();

                        if ($newItemUnit) {
                            $saleItem->update([
                                'item_id'      => $swapItem['item_id'],
                                'item_unit_id' => $newItemUnit->id
                            ]);
                        } else {
                            $fallbackUnit = DB::table('item_units')->where('item_id', $swapItem['item_id'])->first();
                            $saleItem->update([
                                'item_id'      => $swapItem['item_id'],
                                'item_unit_id' => $fallbackUnit?->id ?? $saleItem->item_unit_id
                            ]);
                        }
                    }
                }
            }

            foreach ($sale->items()->with(['itemUnit.unit', 'item'])->get() as $saleItem) {
                $quantity = (float) $saleItem->quantity;
                $unitFactor = (float) $saleItem->itemUnit->conversion_factor;

                if ($saleItem->item && $saleItem->item->is_composite) {
                    $components = ItemComponent::where('parent_item_id', $saleItem->item_id)->get();

                    foreach ($components as $component) {
                        $childItem = Item::find($component->child_item_id);
                        if (!$childItem) continue;

                        $childBaseUnit = ItemUnit::with('unit')
                            ->where('item_id', $childItem->id)
                            ->where('unit_id', $childItem->base_unit_id)
                            ->first();

                        if (!$childBaseUnit) continue;

                        $componentQtyCalculated = $quantity * $unitFactor * (float) $component->quantity;
                        $qty = $sale->invoice_type === 'sale' ? -$componentQtyCalculated : $componentQtyCalculated;
                        $childUnitName = $childBaseUnit->unit->name ?? 'حبة';

                        $this->stockService->recordMovement(
                            $childItem->id,
                            $sale->store_id,
                            $childBaseUnit->id,
                            $sale->invoice_type === 'sale' ? 'sales' : 'adjustment',
                            $sale->invoice_number,
                            $childUnitName,
                            $qty,
                            1.0,
                            (float) $childBaseUnit->cost,
                            $sale->notes
                        );
                    }
                } else {
                    $qty = $sale->invoice_type === 'sale' ? -$quantity : $quantity;
                    $unitName = $saleItem->itemUnit->unit->name ?? 'حبة';

                    $this->stockService->recordMovement(
                        $saleItem->item_id,
                        $sale->store_id,
                        $saleItem->item_unit_id,
                        $sale->invoice_type === 'sale' ? 'sales' : 'adjustment',
                        $sale->invoice_number,
                        $unitName,
                        $qty,
                        $unitFactor,
                        $saleItem->unit_price,
                        $sale->notes
                    );
                }
            }

            $newEntry = $this->generateJournalEntry($sale);

            $sale->update([
                'journal_entry_id'  => $newEntry->id,
                'production_status' => $productionStatus
            ]);

            // مسح كاش الـ PDF لتحديث بيانات الخامات المستبدلة فوراً
            $this->pdfService->clearPdfCache($sale);

            return $sale->load('items.itemUnit.unit');
        });
    }

    /**
     * التحقق الصارم من توفر الرصيد المخزني للأصناف قبل إتمام عملية البيع
     * - للأصناف الخاضعة لنظام التشغيلات: يفرض توفر رصيد صالح في الباتشات ومنع السالب دائماً.
     * - للأصناف العادية: يعمل وفق إعداد stock_control الخاص بالمستخدم كما هو معتاد.
     *
     * @param  array<int, float>  $reusableBatchCaps
     * @throws Exception
     */
    protected function validateStockAvailability(
        array $items,
        int $storeId,
        string $invoiceType,
        int $userId,
        array $reusableBatchCaps = []
    ): void {
        if ($invoiceType !== 'sale') {
            return;
        }

        $user = \App\Models\User::find($userId);
        $userStockControl = (bool) ($user && $user->stock_control);
        $storeModel = Store::find($storeId);
        $unitPolicy = app(StoreUnitPolicyService::class);

        $regularRequiredQuantities = [];
        $batchRequiredQuantities = [];

        foreach ($items as $itemData) {
            $itemUnit = ItemUnit::with(['unit', 'item.baseUnit', 'item.units.unit'])
                ->where('item_id', $itemData['item_id'])
                ->where('id', $itemData['item_unit_id'])
                ->firstOrFail();

            $quantity = (float) $itemData['quantity'];
            $unitFactor = (float) ($itemUnit->conversion_factor ?? 1.0);
            $baseQuantity = round($quantity * $unitFactor, 4);

            if ($itemUnit->item && $itemUnit->item->is_composite) {
                if (!$userStockControl) {
                    continue;
                }

                $components = ItemComponent::where('parent_item_id', $itemUnit->item_id)->get();

                foreach ($components as $component) {
                    $childItem = Item::find($component->child_item_id);
                    if (!$childItem) continue;

                    $childRequiredQty = $baseQuantity * (float) $component->quantity;

                    if (!isset($regularRequiredQuantities[$childItem->id])) {
                        $regularRequiredQuantities[$childItem->id] = [
                            'name' => $childItem->name,
                            'item' => $childItem,
                            'qty'  => 0.0,
                        ];
                    }
                    $regularRequiredQuantities[$childItem->id]['qty'] += $childRequiredQty;
                }
            } elseif ($itemUnit->item && $itemUnit->item->usesBatchTracking()) {
                $itemId = (int) $itemData['item_id'];
                $itemName = $itemUnit->item->name ?? "صنف رقم {$itemId}";

                if (!isset($batchRequiredQuantities[$itemId])) {
                    $batchRequiredQuantities[$itemId] = [
                        'name' => $itemName,
                        'item' => $itemUnit->item,
                        'qty'  => 0.0,
                    ];
                }
                $batchRequiredQuantities[$itemId]['qty'] = round($batchRequiredQuantities[$itemId]['qty'] + $baseQuantity, 4);
            } else {
                if (!$userStockControl) {
                    continue;
                }

                $itemId = (int) $itemData['item_id'];
                $itemName = $itemUnit->item->name ?? "صنف رقم {$itemId}";

                if (!isset($regularRequiredQuantities[$itemId])) {
                    $regularRequiredQuantities[$itemId] = [
                        'name' => $itemName,
                        'item' => $itemUnit->item,
                        'qty'  => 0.0,
                    ];
                }
                $regularRequiredQuantities[$itemId]['qty'] += $baseQuantity;
            }
        }

        // 1. فحص الرصيد الإجمالي للأصناف غير الخاضعة للباتش (عند تفعيل stock_control فقط)
        foreach ($regularRequiredQuantities as $itemId => $demand) {
            $currentStock = (float) (ItemStock::where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->value('current_quantity') ?? 0.0);

            if ($currentStock < $demand['qty']) {
                $availLabel = ($storeModel && $storeModel->wholesale_only && !empty($demand['item']))
                    ? $unitPolicy->formatErrorStockLabel($storeModel, $demand['item'], $currentStock)
                    : (string) $currentStock;
                $reqLabel = ($storeModel && $storeModel->wholesale_only && !empty($demand['item']))
                    ? $unitPolicy->formatErrorStockLabel($storeModel, $demand['item'], $demand['qty'])
                    : (string) $demand['qty'];

                throw new Exception(
                    "عفواً، لا يمكن إتمام عملية البيع لعدم توفر رصيد كافٍ في المخزن للصنف: [ {$demand['name']} ]. " .
                    "الرصيد المتوفر حالياً: ({$availLabel})، والكمية المطلوبة: ({$reqLabel})."
                );
            }
        }

        // 2. فحص الرصيد الصالح في التشغيلات للأصناف الخاضعة لنظام الباتش
        if (!empty($batchRequiredQuantities)) {
            $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
            $today = Carbon::today()->toDateString();

            foreach ($batchRequiredQuantities as $itemId => $demand) {
                $batches = ItemBatch::where('item_id', $itemId)
                    ->where('store_id', $storeId)
                    ->where('is_active', true)
                    ->where('current_quantity', '>', 0.0001)
                    ->get();

                $usableTotal = 0.0;
                foreach ($batches as $batch) {
                    $qty = (float) $batch->current_quantity;
                    if ($blockExpired && $batch->isExpired($today)) {
                        $usableTotal += min($qty, (float) ($reusableBatchCaps[$batch->id] ?? 0.0));
                    } else {
                        $usableTotal += $qty;
                    }
                }

                if (($usableTotal + 0.0001) < $demand['qty']) {
                    $availLabel = ($storeModel && $storeModel->wholesale_only && !empty($demand['item']))
                        ? $unitPolicy->formatErrorStockLabel($storeModel, $demand['item'], $usableTotal)
                        : (string) $usableTotal;
                    $reqLabel = ($storeModel && $storeModel->wholesale_only && !empty($demand['item']))
                        ? $unitPolicy->formatErrorStockLabel($storeModel, $demand['item'], $demand['qty'])
                        : (string) $demand['qty'];

                    throw ValidationException::withMessages([
                        'items' => [
                            "عفواً، لا يمكن إتمام عملية البيع لعدم توفر رصيد صالح كافٍ في التشغيلات للصنف: [ {$demand['name']} ]. " .
                            "الرصيد الصالح المتوفر حالياً: ({$availLabel})، والكمية المطلوبة: ({$reqLabel})."
                        ],
                    ]);
                }
            }
        }
    }
}