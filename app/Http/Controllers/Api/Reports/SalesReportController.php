<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Item;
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
            ->whereNull('sales.deleted_at');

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

        // 4. فلترة حسب المخزن
        if (!empty($validated['store_id'])) {
            $query->where('sales.store_id', (int) $validated['store_id']);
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

        $reportData = $rows->map(function ($row) {
            $soldQty       = round((float) $row->sold_quantity, 4);
            $returnedQty   = round((float) $row->returned_quantity, 4);
            $netQty        = round($soldQty - $returnedQty, 4);

            $salesSubtotal = round((float) $row->sales_subtotal, 2);
            $salesDiscount = round((float) $row->sales_discount, 2);
            $salesTotal    = round((float) $row->sales_total, 2);
            $returnsTotal  = round((float) $row->returns_total, 2);
            $netSales      = round($salesTotal - $returnsTotal, 2);

            return [
                'item_id'                => (int) $row->item_id,
                'item_name'              => $row->item_name,
                'item_type'              => $row->item_type,
                'item_type_lbl'          => $row->item_type === 'service' ? 'خدمي' : 'مخزني',
                'category_name'          => $row->category_name ?? 'بدون تصنيف',
                'base_unit_name'         => $row->base_unit_name ?? 'وحدة',
                'sales_invoices_count'   => (int) $row->sales_invoices_count,
                'returns_invoices_count' => (int) $row->returns_invoices_count,
                'sold_quantity'          => $soldQty,
                'returned_quantity'      => $returnedQty,
                'net_quantity'           => $netQty,
                'sales_subtotal'         => $salesSubtotal,
                'sales_discount'         => $salesDiscount,
                'sales_total'            => $salesTotal,
                'returns_total'          => $returnsTotal,
                'net_sales'              => $netSales,
            ];
        })->values();

        $summary = [
            'total_items'             => $reportData->count(),
            'total_sold_quantity'     => round((float) $reportData->sum('sold_quantity'), 4),
            'total_returned_quantity' => round((float) $reportData->sum('returned_quantity'), 4),
            'total_net_quantity'      => round((float) $reportData->sum('net_quantity'), 4),
            'total_sales_subtotal'    => round((float) $reportData->sum('sales_subtotal'), 2),
            'total_sales_discount'    => round((float) $reportData->sum('sales_discount'), 2),
            'total_sales_amount'      => round((float) $reportData->sum('sales_total'), 2),
            'total_returns_amount'    => round((float) $reportData->sum('returns_total'), 2),
            'total_net_sales'         => round((float) $reportData->sum('net_sales'), 2),
        ];

        return response()->json([
            'success'      => true,
            'summary'      => $summary,
            'grandSummary' => $summary,
            'data'         => $reportData,
        ]);
    }
}