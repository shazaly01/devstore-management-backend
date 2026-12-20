<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\ItemBatchResource;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\Setting;
use App\Services\BatchStockService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemBatchController extends Controller
{
    use AuthorizesRequests;

    protected BatchStockService $batchService;

    public function __construct(BatchStockService $batchService)
    {
        $this->batchService = $batchService;
    }

    /**
     * استعراض وجرد تشغيلات الأصناف وتواريخ الصلاحية مع الفلترة المتقدمة والترتيب حسب FEFO
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', ItemBatch::class);

        $warningDays = (int) ($request->input('warning_days') ?? Setting::get('inventory_expiry_warning_days', 90));
        $today = Carbon::today()->toDateString();
        $warningLimit = Carbon::today()->addDays(max(0, $warningDays))->toDateString();
        $status = $request->input('status', 'available');
        $includeZero = filter_var($request->input('include_zero', false), FILTER_VALIDATE_BOOLEAN);

        $query = ItemBatch::whereHas('item')
            ->with(['item.baseUnit', 'item.units.unit', 'store', 'supplier']);

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->input('store_id') : null);
        if ($effectiveStoreId) {
            $query->where('store_id', $effectiveStoreId);
        }

        if ($request->filled('item_id')) {
            $query->where('item_id', (int) $request->input('item_id'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $normalized = ItemBatch::normalizeBatchNumber($search);

            $query->where(function ($q) use ($search, $normalized) {
                $q->where('batch_number', 'like', "%{$normalized}%")
                  ->orWhereHas('item', function ($itemQ) use ($search) {
                      $itemQ->where('name', 'like', "%{$search}%");
                  });
            });
        }

        switch ($status) {
            case 'available':
                $query->where('is_active', true)
                      ->where('current_quantity', '>', 0.0001)
                      ->whereDate('expiry_date', '>=', $today);
                break;

            case 'expired':
                $query->whereDate('expiry_date', '<', $today);
                if (!$includeZero) {
                    $query->where('current_quantity', '>', 0.0001);
                }
                break;

            case 'expiring_soon':
                $query->whereDate('expiry_date', '>=', $today)
                      ->whereDate('expiry_date', '<=', $warningLimit);
                if (!$includeZero) {
                    $query->where('current_quantity', '>', 0.0001);
                }
                break;

            case 'out_of_stock':
                $query->where('current_quantity', '<=', 0.0001);
                break;

            case 'all':
            default:
                if (!$includeZero && $status !== 'all') {
                    $query->where('current_quantity', '>', 0.0001);
                }
                break;
        }

        $query->fefoOrder();

        if ($request->boolean('all')) {
            return ItemBatchResource::collection($query->get());
        }

        return ItemBatchResource::collection(
            $query->paginate((int) $request->input('per_page', 15))
        );
    }

    /**
     * جلب تشغيلات صنف معين في مستودع محدد مرتبة تلقائياً حسب الأقرب انتهاءً للصلاحية (FEFO)
     */
    public function byItem(Request $request, Item $item): JsonResponse
    {
        $this->authorize('viewAny', ItemBatch::class);

        $onlySellable = filter_var($request->input('only_sellable', true), FILTER_VALIDATE_BOOLEAN);
        $includeZero = filter_var($request->input('include_zero', false), FILTER_VALIDATE_BOOLEAN);
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $today = Carbon::today()->toDateString();

        $query = ItemBatch::with(['item.baseUnit', 'item.units.unit', 'store', 'supplier'])
            ->where('item_id', $item->id);

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->input('store_id') : null);
        if ($effectiveStoreId) {
            $query->where('store_id', $effectiveStoreId);
        }

        if (!$includeZero) {
            $query->where('current_quantity', '>', 0.0001);
        }

        if ($onlySellable) {
            $query->where('is_active', true);
            if ($blockExpired) {
                $query->whereDate('expiry_date', '>=', $today);
            }
        }

        $batches = $query->fefoOrder()->get();

        return response()->json([
            'success' => true,
            'data'    => ItemBatchResource::collection($batches),
        ]);
    }

    /**
     * رادار وتقرير تنبيهات انتهاء الصلاحية (التشغيلات المنتهية والقريبة من الانتهاء وتكلفتها الإجمالية)
     */
    public function expiryAlerts(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ItemBatch::class);

        $warningDays = (int) ($request->input('warning_days') ?? Setting::get('inventory_expiry_warning_days', 90));
        $today = Carbon::today()->toDateString();
        $warningLimit = Carbon::today()->addDays(max(0, $warningDays))->toDateString();
        $filter = $request->input('filter', 'all'); // all | expired | expiring_soon

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->input('store_id') : null);

        $baseQuery = ItemBatch::query()
            ->whereHas('item')
            ->where('current_quantity', '>', 0.0001)
            ->when($effectiveStoreId, fn ($q) => $q->where('store_id', $effectiveStoreId));

        // احتساب ملخص الإحصائيات والتكاليف الإجمالية بدقة قبل تقسيم الصفحات
        $expiredStats = (clone $baseQuery)
            ->whereDate('expiry_date', '<', $today)
            ->selectRaw('COUNT(*) as total_batches, COALESCE(SUM(current_quantity), 0) as total_qty, COALESCE(SUM(current_quantity * unit_cost), 0) as total_cost')
            ->first();

        $expiringSoonStats = (clone $baseQuery)
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', $warningLimit)
            ->selectRaw('COUNT(*) as total_batches, COALESCE(SUM(current_quantity), 0) as total_qty, COALESCE(SUM(current_quantity * unit_cost), 0) as total_cost')
            ->first();

        $listQuery = (clone $baseQuery)
            ->with(['item.baseUnit', 'item.units.unit', 'store', 'supplier']);

        if ($filter === 'expired') {
            $listQuery->whereDate('expiry_date', '<', $today);
        } elseif ($filter === 'expiring_soon') {
            $listQuery->whereDate('expiry_date', '>=', $today)
                      ->whereDate('expiry_date', '<=', $warningLimit);
        } else {
            $listQuery->whereDate('expiry_date', '<=', $warningLimit);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $normalized = ItemBatch::normalizeBatchNumber($search);

            $listQuery->where(function ($q) use ($search, $normalized) {
                $q->where('batch_number', 'like', "%{$normalized}%")
                  ->orWhereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%"));
            });
        }

        $listQuery->fefoOrder();

        if ($request->boolean('all')) {
            $items = ItemBatchResource::collection($listQuery->get())->resolve($request);
            $pagination = null;
        } else {
            $paginated = $listQuery->paginate((int) $request->input('per_page', 15));
            $items = ItemBatchResource::collection($paginated->items())->resolve($request);
            $pagination = [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ];
        }

        return response()->json([
            'success' => true,
            'summary' => [
                'warning_days'             => $warningDays,
                'expired_count'            => (int) ($expiredStats->total_batches ?? 0),
                'expired_quantity'         => round((float) ($expiredStats->total_qty ?? 0), 4),
                'expired_total_cost'       => round((float) ($expiredStats->total_cost ?? 0), 2),
                'expiring_soon_count'      => (int) ($expiringSoonStats->total_batches ?? 0),
                'expiring_soon_quantity'   => round((float) ($expiringSoonStats->total_qty ?? 0), 4),
                'expiring_soon_total_cost' => round((float) ($expiringSoonStats->total_cost ?? 0), 2),
            ],
            'data'    => $items,
            'meta'    => $pagination,
        ]);
    }

    /**
     * تفعيل أو إيقاف تشغيلة محددة إدارياً مع مزامنة أقرب تاريخ صلاحية في بطاقة الصنف فوراً
     */
    public function toggleActive(Request $request, ItemBatch $itemBatch): JsonResponse
    {
        $this->authorize('update', $itemBatch);

        $scopedStoreId = $request->user()?->scopedStoreId();
        if ($scopedStoreId && (int) $itemBatch->store_id !== $scopedStoreId) {
            abort(403, 'عفواً، لا يمكنك تعديل تشغيلة تابعة لمخزن آخر.');
        }

        $itemBatch->update([
            'is_active' => !$itemBatch->is_active,
        ]);

        // إعادة حساب أقرب تاريخ صلاحية نشط للصنف بعد التجميد أو إعادة التفعيل
        $this->batchService->syncItemNearestExpiry((int) $itemBatch->item_id);

        $itemBatch->load(['item.baseUnit', 'item.units.unit', 'store', 'supplier']);

        return response()->json([
            'success' => true,
            'message' => $itemBatch->is_active
                ? "تم تفعيل التشغيلة [{$itemBatch->batch_number}] وإتاحتها للتداول."
                : "تم إيقاف التشغيلة [{$itemBatch->batch_number}] وحظر صرفها.",
            'data'    => new ItemBatchResource($itemBatch),
        ]);
    }
}