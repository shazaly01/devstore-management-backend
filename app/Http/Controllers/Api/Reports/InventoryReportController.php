<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemMovement;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;

class InventoryReportController extends Controller
{
    /**
     * 1. تقرير الأرصدة اللحظية للمستودعات (Current Stock Evaluation)
     * عرض جرد الكميات الحالية المتوفرة مع تفكيك حركي وديناميكي كامل لمصفوفة الوحدات والأسعار وهوامش الربح والتشغيلات
     */
    public function currentStock(Request $request): JsonResponse
    {
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $warningDays = (int) Setting::get('inventory_expiry_warning_days', 90);
        $today = Carbon::today()->toDateString();

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->store_id : null);

        $relations = ['item.baseUnit', 'item.units.unit', 'store'];

        if ($batchesEnabled) {
            $relations['item.batches'] = function ($q) use ($effectiveStoreId) {
                $q->where('current_quantity', '>', 0.0001)
                  ->orderBy('expiry_date', 'asc')
                  ->orderBy('id', 'asc');

                if ($effectiveStoreId) {
                    $q->where('store_id', $effectiveStoreId);
                }
            };
        }

        $query = ItemStock::whereHas('item')
            ->with($relations);

        // فلترة مخصصة أو إلزامية حسب المستودع
        if ($effectiveStoreId) {
            $query->where('store_id', $effectiveStoreId);
        }

        // فلترة شجرية حسب التصنيف (تشمل التصنيف المحدد وكافة التصنيفات الفرعية تحته)
        if ($request->filled('category_id')) {
            $categoryId = (int) $request->category_id;
            $categoryPath = Category::find($categoryId)?->path;

            $query->whereHas('item', function ($q) use ($categoryId, $categoryPath) {
                if (!empty($categoryPath)) {
                    $q->whereHas('category', fn ($qc) => $qc->where('path', 'like', $categoryPath . '%'));
                } else {
                    $q->where('category_id', $categoryId);
                }
            });
        }

        // البحث السريع بالاسم أو الباركود
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('item', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhereHas('barcodes', function ($qb) use ($search) {
                      $qb->where('barcode', 'like', "%{$search}%");
                  });
            });
        }

        $stocks = $query->get();
        $unitPolicy = app(StoreUnitPolicyService::class);
        $categoryPaths = $this->buildCategoryFullPaths();

        $reportData = $stocks->map(function ($stock) use ($batchesEnabled, $blockExpired, $warningDays, $today, $unitPolicy, $categoryPaths) {
            $item = $stock->item;
            if (!$item) {
                return null;
            }

            // التصنيف المحذوف أو غير المحدد يُعامل كصنف بدون تصنيف
            $category = $item->category_id ? ($categoryPaths[$item->category_id] ?? null) : null;

            $baseQty = (float) $stock->current_quantity;
            $units = $item->units ?? collect();

            // جلب تكلفة وسعر الوحدة الأساسية
            $baseUnitConfig = $units->firstWhere('unit_id', $item->base_unit_id);
            $baseCost = $baseUnitConfig ? (float) $baseUnitConfig->cost : 0.00;
            $basePrice = $baseUnitConfig ? (float) $baseUnitConfig->price : 0.00;

            // احتساب نسبة هامش الربح
            $profitMarginPercentage = $baseCost > 0
                ? round((($basePrice - $baseCost) / $baseCost) * 100, 2)
                : 0.00;

            // فرز الوحدات الفرعية الأخرى المتوفرة للصنف
            $nonBaseUnits = $units->where('unit_id', '!=', $item->base_unit_id)->values();
            $unit2Config = $nonBaseUnits->get(0);
            $unit3Config = $nonBaseUnits->get(1);

            $u2Factor = $unit2Config ? (float) ($unit2Config->conversion_factor > 0 ? $unit2Config->conversion_factor : 1.00) : 1.00;
            $u3Factor = $unit3Config ? (float) ($unit3Config->conversion_factor > 0 ? $unit3Config->conversion_factor : 1.00) : 1.00;

            $usesBatchTracking = $batchesEnabled && $item->usesBatchTracking();
            $activeBatchesCount = 0;
            $nearestExpiryDate = null;
            $expiredQuantityBase = 0.00;
            $sellableQuantityBase = $baseQty;
            $batchesList = [];

            $effectiveTotalCostValue = round($baseQty * $baseCost, 2);
            $effectiveUnitCost = $baseCost;

            if ($usesBatchTracking && $item->relationLoaded('batches')) {
                $storeBatches = $item->batches
                    ->where('store_id', (int) $stock->store_id)
                    ->values();

                // قصر عداد التشغيلات النشطة وأقرب تاريخ صلاحية على التشغيلات المفعّلة فقط
                $activeBatches = $storeBatches
                    ->filter(fn ($b) => (bool) $b->is_active)
                    ->values();

                $activeBatchesCount = $activeBatches->count();
                $firstActiveBatch = $activeBatches->first();
                $nearestExpiryDate = $firstActiveBatch && $firstActiveBatch->expiry_date
                    ? Carbon::parse($firstActiveBatch->expiry_date)->format('Y-m-d')
                    : null;

                $expiredQuantityBase = round((float) $storeBatches
                    ->filter(fn ($b) => $b->isExpired($today))
                    ->sum('current_quantity'), 4);

                $sellableQuantityBase = round((float) $storeBatches
                    ->filter(function ($b) use ($blockExpired, $today) {
                        if (!$b->is_active || (float) $b->current_quantity <= 0.0001) {
                            return false;
                        }
                        return !$blockExpired || !$b->isExpired($today);
                    })
                    ->sum('current_quantity'), 4);

                $batchesList = $storeBatches->map(function ($b) use ($warningDays, $today) {
                    $qty = (float) $b->current_quantity;
                    return [
                        'id'                => $b->id,
                        'batch_number'      => $b->batch_number,
                        'expiry_date'       => $b->expiry_date ? Carbon::parse($b->expiry_date)->format('Y-m-d') : null,
                        'days_until_expiry' => $b->daysUntilExpiry($today),
                        'is_expired'        => $b->isExpired($today),
                        'expiry_status'     => $b->getExpiryStatus($warningDays, $today),
                        'current_quantity'  => $qty,
                        'unit_cost'         => (float) $b->unit_cost,
                        'total_cost_value'  => round($qty * (float) $b->unit_cost, 2),
                        'is_active'         => (bool) $b->is_active,
                    ];
                })->values()->all();

                if ($storeBatches->isNotEmpty()) {
                    $effectiveTotalCostValue = round((float) $storeBatches->sum(
                        fn ($b) => (float) $b->current_quantity * (float) $b->unit_cost
                    ), 2);
                    $effectiveUnitCost = $baseQty > 0.0001
                        ? round($effectiveTotalCostValue / $baseQty, 4)
                        : $baseCost;
                }
            }

            $display = $unitPolicy->formatQuantityForStore($stock->store, $item, $baseQty);
            $displayFactor = (float) ($display['factor'] > 0 ? $display['factor'] : 1.0);

            return [
                'stock_id'                => $stock->id,
                'store_id'                => (int) $stock->store_id,
                'store_name'              => $stock->store->name ?? null,
                'store_wholesale_only'    => (bool) ($stock->store?->wholesale_only ?? false),
                'item_id'                 => $item->id,
                'item_name'               => $item->name,
                'category_id'             => $category['id'] ?? null,
                'category_name'           => $category['name'] ?? null,
                'category_full_path'      => $category['full_path'] ?? null,
                'uses_batch_tracking'     => $usesBatchTracking,
                'current_quantity_base'   => $baseQty,
                'display_quantity'        => $display['quantity'],
                'display_unit_name'       => $display['unit_name'],
                'display_factor'          => $displayFactor,
                'display_is_fractional'   => $display['is_fractional'],
                'display_label'           => $display['label'],
                'display_unit_cost'       => round($effectiveUnitCost * $displayFactor, 4),
                'display_unit_price'      => round($basePrice * $displayFactor, 2),
                'sellable_quantity_base'  => $sellableQuantityBase,
                'expired_quantity_base'   => $expiredQuantityBase,
                'active_batches_count'    => $activeBatchesCount,
                'nearest_expiry_date'     => $nearestExpiryDate,
                'batches'                 => $batchesList,
                'unit1_name'              => $item->baseUnit->name ?? null,

                'has_unit2'               => !is_null($unit2Config),
                'qty_in_unit2'            => $unit2Config ? round($baseQty / $u2Factor, 4) : 0.00,
                'unit2_name'              => $unit2Config->unit->name ?? null,

                'has_unit3'               => !is_null($unit3Config),
                'qty_in_unit3'            => $unit3Config ? round($baseQty / $u3Factor, 4) : 0.00,
                'unit3_name'              => $unit3Config->unit->name ?? null,

                'units_breakdown'         => $units->map(function ($u) use ($baseQty) {
                    $f = (float) ($u->conversion_factor > 0 ? $u->conversion_factor : 1.00);
                    return [
                        'unit_id'    => $u->unit_id,
                        'unit_name'  => $u->unit->name ?? null,
                        'quantity'   => round($baseQty / $f, 4),
                        'cost'       => (float) $u->cost,
                        'price'      => (float) $u->price
                    ];
                }),

                'unit_cost'               => $effectiveUnitCost,
                'unit_price'              => $basePrice,
                'profit_margin_percentage'=> $profitMarginPercentage,
                'total_cost_value'        => $effectiveTotalCostValue,
                'total_sale_value'        => round($baseQty * $basePrice, 2)
            ];
        })->filter()->values();

        // احتساب الإجماليات العامة لكروت التقرير مع مراعاة عدم خلط الكراتين مع القطع
        $totalItems = $reportData->count();
        $grandTotalQuantity = (float) $reportData->sum('current_quantity_base');
        $grandTotalCostValue = (float) $reportData->sum('total_cost_value');
        $grandTotalSaleValue = (float) $reportData->sum('total_sale_value');
        $wholesaleCount = $reportData->where('store_wholesale_only', true)->count();
        $allWholesale = $totalItems > 0 && $wholesaleCount === $totalItems;
        $isMixedStores = $wholesaleCount > 0 && $wholesaleCount < $totalItems;
        $quantityMode = $allWholesale ? 'wholesale' : ($isMixedStores ? 'mixed' : 'base');
        $displayGrandTotalQuantity = $allWholesale
            ? round((float) $reportData->sum('display_quantity'), 4)
            : $grandTotalQuantity;

        return response()->json([
            'success' => true,
            'summary' => [
                'total_items'                  => $totalItems,
                'grand_total_quantity'         => $grandTotalQuantity,
                'display_grand_total_quantity' => $displayGrandTotalQuantity,
                'all_wholesale'                => $allWholesale,
                'is_mixed_stores'              => $isMixedStores,
                'quantity_mode'                => $quantityMode,
                'grand_total_cost_value'       => round($grandTotalCostValue, 2),
                'grand_total_sale_value'       => round($grandTotalSaleValue, 2),
            ],
            'data'    => $reportData
        ]);
    }

    /**
     * بناء المسار النصي الكامل لكل تصنيف (مثال: مواد غذائية > عصائر) باستعلام واحد مهما بلغ عمق الشجرة
     *
     * @return array<int, array{id: int, name: string, full_path: string}>
     */
    private function buildCategoryFullPaths(): array
    {
        $categories = Category::query()->get(['id', 'parent_id', 'name'])->keyBy('id');
        $result = [];

        foreach ($categories as $category) {
            $names = [];
            $visited = [];
            $current = $category;

            while ($current && !isset($visited[$current->id])) {
                $visited[$current->id] = true;
                array_unshift($names, $current->name);
                $current = $current->parent_id ? $categories->get($current->parent_id) : null;
            }

            $result[$category->id] = [
                'id'        => $category->id,
                'name'      => $category->name,
                'full_path' => implode(' > ', $names),
            ];
        }

        return $result;
    }

    /**
     * 2. كارت حركة الصنف التفصيلي (Stock Card / Item Ledger)
     * يدعم تتبع الحركات العامة للصنف أو التصفية حسب تشغيلة محددة (Batch)
     */
    public function stockCard(Request $request): JsonResponse
    {
        $request->validate([
            'item_id'       => ['required', 'exists:items,id'],
            'item_batch_id' => ['nullable', 'integer', 'exists:item_batches,id'],
            'batch_number'  => ['nullable', 'string', 'max:100'],
        ]);

        $itemId = (int) $request->item_id;
        $storeId = $request->user()?->scopedStoreId()
            ?? ($request->store_id ? (int) $request->store_id : null);
        $itemBatchId = $request->filled('item_batch_id') ? (int) $request->item_batch_id : null;
        $batchNumber = $request->filled('batch_number')
            ? ItemBatch::normalizeBatchNumber((string) $request->batch_number)
            : null;

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;

        $openingQuery = ItemMovement::where('item_id', $itemId);
        if ($storeId) {
            $openingQuery->where('store_id', $storeId);
        }
        if ($itemBatchId !== null) {
            $openingQuery->where('item_batch_id', $itemBatchId);
        } elseif ($batchNumber !== null) {
            $openingQuery->where('batch_number', $batchNumber);
        }

        if ($fromDate) {
            $openingQuery->where('created_at', '<', $fromDate);
            $openingBalance = (float) $openingQuery->sum('base_quantity');
        } else {
            $openingBalance = 0.00;
        }

        $movementsQuery = ItemMovement::with(['store', 'itemUnit.unit'])->where('item_id', $itemId);
        if ($storeId) {
            $movementsQuery->where('store_id', $storeId);
        }
        if ($itemBatchId !== null) {
            $movementsQuery->where('item_batch_id', $itemBatchId);
        } elseif ($batchNumber !== null) {
            $movementsQuery->where('batch_number', $batchNumber);
        }
        if ($fromDate) {
            $movementsQuery->where('created_at', '>=', $fromDate);
        }
        if ($toDate) {
            $movementsQuery->where('created_at', '<=', $toDate);
        }

        $movements = $movementsQuery->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $itemModel = Item::with(['baseUnit', 'units.unit'])->find($itemId);
        $storeModel = $storeId ? Store::find($storeId) : null;
        $unitPolicy = app(StoreUnitPolicyService::class);
        $isWholesaleView = (bool) ($storeModel?->wholesale_only && $itemModel);

        $runningBalance = $openingBalance;
        $reportLines = [];

        foreach ($movements as $move) {
            $baseQty = (float) $move->base_quantity;
            $runningBalance += $baseQty;

            $displayRunning = $isWholesaleView
                ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $runningBalance)
                : null;
            $displayMove = $isWholesaleView
                ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $baseQty)
                : null;

            $reportLines[] = [
                'id'                      => $move->id,
                'date'                    => $move->created_at->format('Y-m-d H:i:s'),
                'movement_type'           => $move->movement_type,
                'document_no'             => $move->document_no,
                'store_name'              => $move->store->name ?? null,
                'unit_name_used'          => $move->unit_name_used,
                'item_batch_id'           => $move->item_batch_id,
                'batch_number'            => $move->batch_number,
                'expiry_date'             => $move->expiry_date ? Carbon::parse($move->expiry_date)->format('Y-m-d') : null,
                'quantity'                => (float) $move->quantity,
                'base_quantity'           => $baseQty,
                'display_quantity'        => $displayMove ? $displayMove['quantity'] : (float) $move->quantity,
                'display_label'           => $displayMove ? $displayMove['label'] : null,
                'cost_price'              => (float) $move->cost_price,
                'direction'               => $baseQty >= 0 ? 'in' : 'out',
                'direction_lbl'           => $baseQty >= 0 ? 'وارد / حيازة' : 'صادر / منصرف',
                'running_balance'         => $runningBalance,
                'display_running_balance' => $displayRunning ? $displayRunning['quantity'] : $runningBalance,
                'display_running_label'   => $displayRunning ? $displayRunning['label'] : null,
                'notes'                   => $move->notes
            ];
        }

        $displayOpening = $isWholesaleView
            ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $openingBalance)
            : null;
        $displayClosing = $isWholesaleView
            ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $runningBalance)
            : null;

        $filteredBatchInfo = null;
        if ($itemBatchId !== null) {
            $batchRecord = ItemBatch::where('item_id', $itemId)
                ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
                ->find($itemBatchId);
            if ($batchRecord) {
                $filteredBatchInfo = [
                    'id'               => $batchRecord->id,
                    'batch_number'     => $batchRecord->batch_number,
                    'expiry_date'      => $batchRecord->expiry_date?->format('Y-m-d'),
                    'current_quantity' => (float) $batchRecord->current_quantity,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'meta'    => [
                'item_id'                 => $itemId,
                'item_name'               => $itemModel->name ?? '',
                'uses_batch_tracking'     => $itemModel ? $itemModel->usesBatchTracking() : false,
                'filtered_batch'          => $filteredBatchInfo,
                'opening_balance'         => $openingBalance,
                'closing_balance'         => $runningBalance,
                'store_wholesale_only'    => $isWholesaleView,
                'display_unit_name'       => $displayClosing['unit_name'] ?? $itemModel?->baseUnit?->name,
                'display_factor'          => $displayClosing['factor'] ?? 1.0,
                'display_opening_balance' => $displayOpening['quantity'] ?? $openingBalance,
                'display_opening_label'   => $displayOpening['label'] ?? null,
                'display_closing_balance' => $displayClosing['quantity'] ?? $runningBalance,
                'display_closing_label'   => $displayClosing['label'] ?? null,
            ],
            'data'    => $reportLines
        ]);
    }

    /**
     * البحث الخادمي المحدود عن أصناف تقرير بطاقة الحركة.
     * لا يتطلب تحديد مستودع، ولا يحمل كامل قائمة الأصناف.
     */
    public function searchStockCardItems(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $search = trim($validated['search']);

        $items = Item::query()
            ->select(['id', 'name'])
            ->where('item_type', 'product')
            ->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhereHas('barcodes', function ($barcodeQuery) use ($search) {
                        // الحفاظ على سلوك البحث الحالي: مطابقة الباركود بالكامل.
                        $barcodeQuery->where('barcode', $search);
                    });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit(20)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    /**
     * 3. تقرير تقييم المخزون المالي (Inventory Valuation Report)
     */
    public function stockValuation(Request $request): JsonResponse
    {
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->store_id : null);
        $relations = ['item.baseUnit', 'item.units', 'store'];

        if ($batchesEnabled) {
            $relations['item.batches'] = function ($q) use ($effectiveStoreId) {
                $q->where('current_quantity', '>', 0.0001);
                if ($effectiveStoreId) {
                    $q->where('store_id', $effectiveStoreId);
                }
            };
        }

        $query = ItemStock::whereHas('item')
            ->with($relations);

        if ($effectiveStoreId) {
            $query->where('store_id', $effectiveStoreId);
        }

        $stocks = $query->get();

        $totalValuation = 0.00;
        $unitPolicy = app(StoreUnitPolicyService::class);
        $itemsData = $stocks->map(function ($stock) use (&$totalValuation, $batchesEnabled, $unitPolicy) {
            $item = $stock->item;
            if (!$item) {
                return null;
            }

            $qty = (float) $stock->current_quantity;
            $units = $item->units ?? collect();

            $baseUnitConfig = $units->firstWhere('unit_id', $item->base_unit_id);
            $cost = $baseUnitConfig ? (float) $baseUnitConfig->cost : 0.00;
            $lineValue = $qty * $cost;

            if ($batchesEnabled && $item->usesBatchTracking() && $item->relationLoaded('batches')) {
                $storeBatches = $item->batches
                    ->where('store_id', (int) $stock->store_id)
                    ->values();

                if ($storeBatches->isNotEmpty()) {
                    $lineValue = (float) $storeBatches->sum(
                        fn ($b) => (float) $b->current_quantity * (float) $b->unit_cost
                    );
                    $cost = $qty > 0.0001 ? round($lineValue / $qty, 4) : $cost;
                }
            }

            $totalValuation += $lineValue;
            $display = $unitPolicy->formatQuantityForStore($stock->store, $item, $qty);
            $displayFactor = (float) ($display['factor'] > 0 ? $display['factor'] : 1.0);

            return [
                'store_name'           => $stock->store->name ?? null,
                'store_wholesale_only' => (bool) ($stock->store?->wholesale_only ?? false),
                'item_id'              => $item->id,
                'item_name'            => $item->name,
                'current_quantity'     => $qty,
                'unit_name'            => $item->baseUnit->name ?? null,
                'display_quantity'     => $display['quantity'],
                'display_unit_name'    => $display['unit_name'],
                'display_factor'       => $displayFactor,
                'display_label'        => $display['label'],
                'display_unit_cost'    => round($cost * $displayFactor, 4),
                'unit_cost'            => $cost,
                'total_value'          => round($lineValue, 2)
            ];
        })->filter()->values();

        return response()->json([
            'success'               => true,
            'total_inventory_value' => round($totalValuation, 2),
            'data'                  => $itemsData
        ]);
    }

    /**
     * 4. تقرير ملخص التسويات وفروقات الجرد (Stock Adjustments Summary)
     */
    public function adjustmentsSummary(Request $request): JsonResponse
    {
        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->store_id : null);
        $query = StockAdjustment::with(['store', 'user', 'items.item']);

        if ($effectiveStoreId) {
            $query->where('store_id', $effectiveStoreId);
        }

        if ($request->filled('from_date')) {
            $query->where('adjustment_date', '>=', Carbon::parse($request->from_date)->startOfDay());
        }

        if ($request->filled('to_date')) {
            $query->where('adjustment_date', '<=', Carbon::parse($request->to_date)->endOfDay());
        }

        $adjustments = $query->latest('adjustment_date')->get();

        $grandTotalShortage = 0.00;
        $grandTotalSurplus = 0.00;

        $reportData = $adjustments->map(function ($adj) use (&$grandTotalShortage, &$grandTotalSurplus) {
            $shortageValue = 0.00;
            $surplusValue = 0.00;

            foreach ($adj->items as $item) {
                $diff = (float) $item->quantity_difference;
                $cost = (float) $item->unit_cost;
                $value = abs($diff * $cost);

                if ($diff < 0) {
                    $shortageValue += $value;
                } else {
                    $surplusValue += $value;
                }
            }

            $grandTotalShortage += $shortageValue;
            $grandTotalSurplus += $surplusValue;

            return [
                'id'                 => $adj->id,
                'adjustment_number'  => $adj->adjustment_number,
                'date'               => $adj->adjustment_date->format('Y-m-d H:i:s'),
                'store_name'         => $adj->store->name ?? null,
                'created_by'         => $adj->user->full_name ?? $adj->user->name ?? null,
                'shortage_value'     => round($shortageValue, 2),
                'surplus_value'      => round($surplusValue, 2),
                'items_count'        => $adj->items->count(),
                'notes'              => $adj->notes
            ];
        });

        return response()->json([
            'success'              => true,
            'grand_total_shortage' => round($grandTotalShortage, 2),
            'grand_total_surplus'  => round($grandTotalSurplus, 2),
            'data'                 => $reportData
        ]);
    }
}