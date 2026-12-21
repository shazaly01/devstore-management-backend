<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Store;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesReportController extends Controller
{
    /**
     * البحث الخادمي السريع عن الأصناف (المخزنية والخدمية) لاستخدامها في فلتر التقرير
     */
    public function searchItems(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        $search = trim($validated['search']);

        $items = Item::query()
            ->with('category:id,name')
            ->select(['id', 'name', 'item_type', 'category_id'])
            ->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhereHas('barcodes', function ($barcodeQuery) use ($search) {
                        $barcodeQuery->where('barcode', $search);
                    });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->map(function (Item $item) {
                return [
                    'id'            => $item->id,
                    'name'          => $item->name,
                    'item_type'     => $item->item_type,
                    'item_type_lbl' => $item->item_type === 'service' ? 'خدمي' : 'مخزني',
                    'category_name' => $item->category?->name ?? 'بدون تصنيف',
                ];
            });

        return response()->json([
            'success' => true,
            'data'    => $items,
        ]);
    }

    /**
     * التقرير الشامل لمبيعات ومرتجعات الأصناف والخدمات والبراندات والتصنيفات
     */
    public function itemsSummary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item_id'     => ['nullable', 'integer', 'exists:items,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'item_type'   => ['nullable', 'string', 'in:product,service'],
            'store_id'    => ['nullable', 'integer', 'exists:stores,id'],
            'search'      => ['nullable', 'string', 'max:150'],
            'from_date'   => ['nullable', 'date'],
            'to_date'     => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $query = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('items', 'sale_items.item_id', '=', 'items.id')
            ->leftJoin('item_units', 'sale_items.item_unit_id', '=', 'item_units.id')
            ->leftJoin('categories', 'items.category_id', '=', 'categories.id')
            ->leftJoin('units as base_units', 'items.base_unit_id', '=', 'base_units.id')
            ->whereNull('sales.deleted_at')
            ->where('sales.status', Sale::STATUS_CONFIRMED);

        // 1. فلترة حسب صنف محدد (مثل خدمة التوصيل أو صنف بعينه)
        if (!empty($validated['item_id'])) {
            $query->where('items.id', (int) $validated['item_id']);
        }

        // 2. فلترة شجرية حسب التصنيف (تشمل التصنيف المحدد وكافة التصنيفات الفرعية تحته)
        if (!empty($validated['category_id'])) {
            $category = Category::withTrashed()->find((int) $validated['category_id']);
            if ($category && !empty($category->path)) {
                $query->where('categories.path', 'like', $category->path . '%');
            } else {
                $query->where('items.category_id', (int) $validated['category_id']);
            }
        }

        // 3. فلترة حسب نوع الصنف (مخزني product / خدمي service)
        if (!empty($validated['item_type'])) {
            $query->where('items.item_type', $validated['item_type']);
        }

        // 4. فلترة حسب المخزن ومركز التكلفة (إلزامية للمستخدم المقيّد)
        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? (!empty($validated['store_id']) ? (int) $validated['store_id'] : null);
        $effectiveCostCenterId = $request->user()?->scopedCostCenterId();

        if ($effectiveStoreId) {
            $query->where('sales.store_id', $effectiveStoreId);
        }
        if ($effectiveCostCenterId) {
            $query->where('sales.cost_center_id', $effectiveCostCenterId);
        }

        // 5. بحث نصي حر بالبراند أو جزء من اسم الصنف أو الباركود
        if (!empty($validated['search'])) {
            $search = trim($validated['search']);
            $query->where(function ($subQuery) use ($search) {
                $subQuery->where('items.name', 'like', "%{$search}%")
                    ->orWhereExists(function ($barcodeQuery) use ($search) {
                        $barcodeQuery->select(DB::raw(1))
                            ->from('item_barcodes')
                            ->whereColumn('item_barcodes.item_id', 'items.id')
                            ->where('item_barcodes.barcode', $search);
                    });
            });
        }

        // 6. فلترة حسب نطاق تاريخ الفاتورة
        if (!empty($validated['from_date'])) {
            $fromDate = Carbon::parse($validated['from_date'])->startOfDay();
            $query->where('sales.invoice_date', '>=', $fromDate);
        }

        if (!empty($validated['to_date'])) {
            $toDate = Carbon::parse($validated['to_date'])->endOfDay();
            $query->where('sales.invoice_date', '<=', $toDate);
        }

        $rows = $query
            ->select([
                'items.id as item_id',
                'items.name as item_name',
                'items.item_type',
                'categories.name as category_name',
                'base_units.name as base_unit_name',
                DB::raw("COUNT(DISTINCT CASE WHEN sales.invoice_type = 'sale' THEN sales.id END) as sales_invoices_count"),
                DB::raw("COUNT(DISTINCT CASE WHEN sales.invoice_type = 'return' THEN sales.id END) as returns_invoices_count"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'sale' THEN sale_items.quantity * COALESCE(item_units.conversion_factor, 1) ELSE 0 END), 0) as sold_quantity"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'return' THEN sale_items.quantity * COALESCE(item_units.conversion_factor, 1) ELSE 0 END), 0) as returned_quantity"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'sale' THEN sale_items.subtotal ELSE 0 END), 0) as sales_subtotal"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'sale' THEN sale_items.discount_amount ELSE 0 END), 0) as sales_discount"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'sale' THEN sale_items.grand_total ELSE 0 END), 0) as sales_total"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'return' THEN sale_items.grand_total ELSE 0 END), 0) as returns_total"),
                DB::raw("COALESCE(SUM(CASE WHEN sales.invoice_type = 'sale' THEN sale_items.grand_total ELSE -sale_items.grand_total END), 0) as net_sales_order"),
            ])
            ->groupBy([
                'items.id',
                'items.name',
                'items.item_type',
                'categories.name',
                'base_units.name',
            ])
            ->orderByDesc('net_sales_order')
            ->orderBy('items.name')
            ->get();

        $storeModel = $effectiveStoreId ? Store::find($effectiveStoreId) : null;
        $isWholesaleStore = (bool) ($storeModel?->wholesale_only ?? false);
        $unitPolicy = app(StoreUnitPolicyService::class);
        $itemsById = $isWholesaleStore && $rows->isNotEmpty()
            ? Item::with(['baseUnit', 'units.unit'])->whereIn('id', $rows->pluck('item_id')->all())->get()->keyBy('id')
            : collect();

        $reportData = $rows->map(function ($row) use ($isWholesaleStore, $storeModel, $itemsById, $unitPolicy) {
            $soldQty       = round((float) $row->sold_quantity, 4);
            $returnedQty   = round((float) $row->returned_quantity, 4);
            $netQty        = round($soldQty - $returnedQty, 4);

            $salesSubtotal = round((float) $row->sales_subtotal, 2);
            $salesDiscount = round((float) $row->sales_discount, 2);
            $salesTotal    = round((float) $row->sales_total, 2);
            $returnsTotal  = round((float) $row->returns_total, 2);
            $netSales      = round($salesTotal - $returnsTotal, 2);

            $itemModel = $isWholesaleStore ? $itemsById->get((int) $row->item_id) : null;
            $displaySold = $itemModel ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $soldQty) : null;
            $displayReturned = $itemModel ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $returnedQty) : null;
            $displayNet = $itemModel ? $unitPolicy->formatQuantityForStore($storeModel, $itemModel, $netQty) : null;

            return [
                'item_id'                   => (int) $row->item_id,
                'item_name'                 => $row->item_name,
                'item_type'                 => $row->item_type,
                'item_type_lbl'             => $row->item_type === 'service' ? 'خدمي' : 'مخزني',
                'category_name'             => $row->category_name ?? 'بدون تصنيف',
                'base_unit_name'            => $row->base_unit_name ?? 'وحدة',
                'store_wholesale_only'      => $isWholesaleStore,
                'display_unit_name'         => $displayNet['unit_name'] ?? ($row->base_unit_name ?? 'وحدة'),
                'display_sold_quantity'     => $displaySold['quantity'] ?? $soldQty,
                'display_returned_quantity' => $displayReturned['quantity'] ?? $returnedQty,
                'display_net_quantity'      => $displayNet['quantity'] ?? $netQty,
                'display_sold_label'        => $displaySold['label'] ?? null,
                'display_returned_label'    => $displayReturned['label'] ?? null,
                'display_net_label'         => $displayNet['label'] ?? null,
                'sales_invoices_count'      => (int) $row->sales_invoices_count,
                'returns_invoices_count'    => (int) $row->returns_invoices_count,
                'sold_quantity'             => $soldQty,
                'returned_quantity'         => $returnedQty,
                'net_quantity'              => $netQty,
                'sales_subtotal'            => $salesSubtotal,
                'sales_discount'            => $salesDiscount,
                'sales_total'               => $salesTotal,
                'returns_total'             => $returnsTotal,
                'net_sales'                 => $netSales,
            ];
        })->values();

        $summary = [
            'total_items'                   => $reportData->count(),
            'quantity_mode'                 => $isWholesaleStore ? 'wholesale' : 'base',
            'total_sold_quantity'           => round((float) $reportData->sum('sold_quantity'), 4),
            'total_returned_quantity'       => round((float) $reportData->sum('returned_quantity'), 4),
            'total_net_quantity'            => round((float) $reportData->sum('net_quantity'), 4),
            'display_total_sold_quantity'   => round((float) $reportData->sum('display_sold_quantity'), 4),
            'display_total_returned_quantity' => round((float) $reportData->sum('display_returned_quantity'), 4),
            'display_total_net_quantity'    => round((float) $reportData->sum('display_net_quantity'), 4),
            'total_sales_subtotal'          => round((float) $reportData->sum('sales_subtotal'), 2),
            'total_sales_discount'          => round((float) $reportData->sum('sales_discount'), 2),
            'total_sales_amount'            => round((float) $reportData->sum('sales_total'), 2),
            'total_returns_amount'          => round((float) $reportData->sum('returns_total'), 2),
            'total_net_sales'               => round((float) $reportData->sum('net_sales'), 2),
        ];

        return response()->json([
            'success'      => true,
            'summary'      => $summary,
            'grandSummary' => $summary,
            'data'         => $reportData,
        ]);
    }

    /**
     * تقرير أداء مناديب المبيعات (المبيعات، المرتجعات، التحصيلات الفعلية، والعمولات المستحقة)
     */
    public function representativesPerformance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
            'territory'               => ['nullable', 'string', 'max:255'],
            'store_id'                => ['nullable', 'integer', 'exists:stores,id'],
            'is_active'               => ['nullable', 'boolean'],
            'from_date'               => ['nullable', 'date'],
            'to_date'                 => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $repsQuery = SalesRepresentative::query()
            ->select(['id', 'account_id', 'code', 'name', 'phone', 'territory', 'commission_rate', 'sales_commission_rate', 'opening_balance', 'current_balance', 'is_active'])
            ->when(!empty($validated['sales_representative_id']), fn ($q) => $q->where('id', (int) $validated['sales_representative_id']))
            ->when(!empty($validated['territory']), function ($q) use ($validated) {
                $territory = trim((string) $validated['territory']);
                $q->where('territory', 'like', "%{$territory}%");
            })
            ->when(array_key_exists('is_active', $validated) && $validated['is_active'] !== null, function ($q) use ($validated) {
                $q->where('is_active', (bool) $validated['is_active']);
            })
            ->orderBy('name')
            ->orderBy('id');

        $representatives = $repsQuery->get();
        $repIds = $representatives->pluck('id')->all();

        $fromDate = !empty($validated['from_date']) ? Carbon::parse($validated['from_date'])->startOfDay() : null;
        $toDate = !empty($validated['to_date']) ? Carbon::parse($validated['to_date'])->endOfDay() : null;

        $salesStats = collect();
        $invoiceCollectionStats = collect();
        $voucherStats = collect();
        $payoutStats = collect();

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? (!empty($validated['store_id']) ? (int) $validated['store_id'] : null);
        $effectiveCostCenterId = $request->user()?->scopedCostCenterId();
        $isScoped = $effectiveStoreId !== null || $effectiveCostCenterId !== null;

        if (!empty($repIds)) {
            $salesQuery = DB::table('sales')
                ->whereNull('deleted_at')
                ->where('status', Sale::STATUS_CONFIRMED)
                ->whereIn('sales_representative_id', $repIds);

            if ($effectiveStoreId) {
                $salesQuery->where('store_id', $effectiveStoreId);
            }
            if ($effectiveCostCenterId) {
                $salesQuery->where('cost_center_id', $effectiveCostCenterId);
            }
            if ($fromDate) {
                $salesQuery->where('invoice_date', '>=', $fromDate);
            }
            if ($toDate) {
                $salesQuery->where('invoice_date', '<=', $toDate);
            }

            $salesStats = $salesQuery
                ->select([
                    'sales_representative_id',
                    DB::raw("COUNT(CASE WHEN invoice_type = 'sale' THEN 1 END) as sales_invoices_count"),
                    DB::raw("COUNT(CASE WHEN invoice_type = 'return' THEN 1 END) as returns_invoices_count"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN grand_total ELSE 0 END), 0) as sales_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'return' THEN grand_total ELSE 0 END), 0) as returns_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN COALESCE(sales_commission_amount, 0) ELSE 0 END), 0) as sales_commission_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'return' THEN COALESCE(sales_commission_amount, 0) ELSE 0 END), 0) as returns_sales_commission_total"),
                ])
                ->groupBy('sales_representative_id')
                ->get()
                ->keyBy('sales_representative_id');

            $invoiceCollectionsQuery = DB::table('sales')
                ->whereNull('deleted_at')
                ->where('status', Sale::STATUS_CONFIRMED)
                ->whereIn('collection_representative_id', $repIds);

            if ($effectiveStoreId) {
                $invoiceCollectionsQuery->where('store_id', $effectiveStoreId);
            }
            if ($effectiveCostCenterId) {
                $invoiceCollectionsQuery->where('cost_center_id', $effectiveCostCenterId);
            }
            if ($fromDate) {
                $invoiceCollectionsQuery->where('invoice_date', '>=', $fromDate);
            }
            if ($toDate) {
                $invoiceCollectionsQuery->where('invoice_date', '<=', $toDate);
            }

            $invoiceCollectionStats = $invoiceCollectionsQuery
                ->select([
                    'collection_representative_id',
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN CASE WHEN cash_amount IS NOT NULL OR bank_amount IS NOT NULL THEN COALESCE(cash_amount, 0) + COALESCE(bank_amount, 0) WHEN payment_type IN ('cash', 'card') THEN grand_total ELSE 0 END ELSE 0 END), 0) as invoice_collections_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'return' AND payment_type IN ('cash', 'card') THEN grand_total ELSE 0 END), 0) as cash_returns_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN COALESCE(commission_amount, 0) ELSE 0 END), 0) as invoice_collection_commission_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'return' THEN COALESCE(commission_amount, 0) ELSE 0 END), 0) as returns_collection_commission_total"),
                ])
                ->groupBy('collection_representative_id')
                ->get()
                ->keyBy('collection_representative_id');

            $vouchersQuery = DB::table('vouchers')
                ->whereNull('deleted_at')
                ->where('status', 'confirmed')
                ->where('voucher_type', 'receipt')
                ->where('sub_ledger_type', Customer::class)
                ->whereIn('sales_representative_id', $repIds);

            if ($effectiveCostCenterId) {
                $vouchersQuery->where('cost_center_id', $effectiveCostCenterId);
            }
            if ($fromDate) {
                $vouchersQuery->where('voucher_date', '>=', $fromDate);
            }
            if ($toDate) {
                $vouchersQuery->where('voucher_date', '<=', $toDate);
            }

            $voucherStats = $vouchersQuery
                ->select([
                    'sales_representative_id',
                    DB::raw('COUNT(*) as receipt_vouchers_count'),
                    DB::raw('COALESCE(SUM(amount), 0) as vouchers_collections_total'),
                    DB::raw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as vouchers_commission_total'),
                ])
                ->groupBy('sales_representative_id')
                ->get()
                ->keyBy('sales_representative_id');

            $payoutsQuery = DB::table('vouchers')
                ->whereNull('deleted_at')
                ->where('status', 'confirmed')
                ->whereIn('voucher_type', ['payment', 'receipt'])
                ->where('sub_ledger_type', SalesRepresentative::class)
                ->whereIn('sub_ledger_id', $repIds);

            if ($effectiveCostCenterId) {
                $payoutsQuery->where('cost_center_id', $effectiveCostCenterId);
            }
            if ($fromDate) {
                $payoutsQuery->where('voucher_date', '>=', $fromDate);
            }
            if ($toDate) {
                $payoutsQuery->where('voucher_date', '<=', $toDate);
            }

            $payoutStats = $payoutsQuery
                ->select([
                    'sub_ledger_id',
                    DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'payment' THEN amount ELSE 0 END), 0) as paid_out_total"),
                    DB::raw("COALESCE(SUM(CASE WHEN voucher_type = 'receipt' THEN amount ELSE 0 END), 0) as recovered_total"),
                ])
                ->groupBy('sub_ledger_id')
                ->get()
                ->keyBy('sub_ledger_id');
        }

        $reportData = $representatives->map(function (SalesRepresentative $rep) use ($salesStats, $invoiceCollectionStats, $voucherStats, $payoutStats, $isScoped) {
            $s = $salesStats->get($rep->id);
            $c = $invoiceCollectionStats->get($rep->id);
            $v = $voucherStats->get($rep->id);
            $p = $payoutStats->get($rep->id);

            $salesTotal = round((float) ($s->sales_total ?? 0), 2);
            $returnsTotal = round((float) ($s->returns_total ?? 0), 2);
            $netSales = round($salesTotal - $returnsTotal, 2);

            $invoiceCollections = round((float) ($c->invoice_collections_total ?? 0), 2);
            $vouchersCollections = round((float) ($v->vouchers_collections_total ?? 0), 2);
            $cashReturnsTotal = round((float) ($c->cash_returns_total ?? 0), 2);
            $netCollections = round($invoiceCollections + $vouchersCollections - $cashReturnsTotal, 2);

            $salesCommission = round((float) ($s->sales_commission_total ?? 0), 2);
            $returnsSalesCommission = round((float) ($s->returns_sales_commission_total ?? 0), 2);
            $earnedSalesCommission = round($salesCommission - $returnsSalesCommission, 2);

            $invoiceCollectionCommission = round((float) ($c->invoice_collection_commission_total ?? 0), 2);
            $vouchersCommission = round((float) ($v->vouchers_commission_total ?? 0), 2);
            $returnsCollectionCommission = round((float) ($c->returns_collection_commission_total ?? 0), 2);
            $earnedCollectionCommission = round($invoiceCollectionCommission + $vouchersCommission - $returnsCollectionCommission, 2);

            $earnedCommission = round($earnedSalesCommission + $earnedCollectionCommission, 2);

            $paidOutAmount = round((float) ($p->paid_out_total ?? 0), 2);
            $recoveredAmount = round((float) ($p->recovered_total ?? 0), 2);
            $netPaidOutAmount = round($paidOutAmount - $recoveredAmount, 2);

            return [
                'sales_representative_id'      => $rep->id,
                'account_id'                   => $rep->account_id,
                'code'                         => $rep->code,
                'name'                         => $rep->name,
                'phone'                        => $rep->phone,
                'territory'                    => $rep->territory,
                'commission_rate'              => (float) $rep->commission_rate,
                'sales_commission_rate'        => (float) ($rep->sales_commission_rate ?? 0),
                'is_active'                    => (bool) $rep->is_active,
                'sales_invoices_count'         => (int) ($s->sales_invoices_count ?? 0),
                'returns_invoices_count'       => (int) ($s->returns_invoices_count ?? 0),
                'receipt_vouchers_count'       => (int) ($v->receipt_vouchers_count ?? 0),
                'sales_total'                  => $salesTotal,
                'returns_total'                => $returnsTotal,
                'net_sales'                    => $netSales,
                'invoice_collections'          => $invoiceCollections,
                'vouchers_collections'         => $vouchersCollections,
                'cash_returns_total'           => $cashReturnsTotal,
                'net_collections'              => $netCollections,
                'earned_sales_commission'      => $earnedSalesCommission,
                'earned_collection_commission' => $earnedCollectionCommission,
                'earned_commission'            => $earnedCommission,
                'paid_out_amount'              => $paidOutAmount,
                'recovered_amount'             => $recoveredAmount,
                'net_paid_out_amount'          => $netPaidOutAmount,
                'opening_balance'              => $isScoped ? null : round((float) $rep->opening_balance, 2),
                'current_balance'              => $isScoped ? null : round((float) $rep->current_balance, 2),
            ];
        })->sortByDesc('net_collections')->values();

        $summary = [
            'total_representatives'              => $reportData->count(),
            'total_sales_invoices'               => (int) $reportData->sum('sales_invoices_count'),
            'total_returns_invoices'             => (int) $reportData->sum('returns_invoices_count'),
            'total_receipt_vouchers'             => (int) $reportData->sum('receipt_vouchers_count'),
            'total_sales_amount'                 => round((float) $reportData->sum('sales_total'), 2),
            'total_returns_amount'               => round((float) $reportData->sum('returns_total'), 2),
            'total_net_sales'                    => round((float) $reportData->sum('net_sales'), 2),
            'total_net_collections'              => round((float) $reportData->sum('net_collections'), 2),
            'total_earned_sales_commission'      => round((float) $reportData->sum('earned_sales_commission'), 2),
            'total_earned_collection_commission' => round((float) $reportData->sum('earned_collection_commission'), 2),
            'total_earned_commission'            => round((float) $reportData->sum('earned_commission'), 2),
            'total_paid_out_amount'              => round((float) $reportData->sum('paid_out_amount'), 2),
            'total_recovered_amount'             => round((float) $reportData->sum('recovered_amount'), 2),
            'total_net_paid_out_amount'          => round((float) $reportData->sum('net_paid_out_amount'), 2),
            'total_opening_balance'              => $isScoped ? null : round((float) $reportData->sum('opening_balance'), 2),
            'total_current_balance'              => $isScoped ? null : round((float) $reportData->sum('current_balance'), 2),
        ];

        return response()->json([
            'success'      => true,
            'summary'      => $summary,
            'grandSummary' => $summary,
            'data'         => $reportData,
        ]);
    }
}