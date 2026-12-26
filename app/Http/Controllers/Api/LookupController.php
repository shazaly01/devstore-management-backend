<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Item\RefreshStockRequest;
use App\Http\Resources\Api\Lookup\BankLookupResource;
use App\Http\Resources\Api\Lookup\CategoryLookupResource;
use App\Http\Resources\Api\Lookup\CostCenterLookupResource;
use App\Http\Resources\Api\Lookup\CustomerLookupResource;
use App\Http\Resources\Api\Lookup\ItemLookupResource;
use App\Http\Resources\Api\Lookup\SalesRepresentativeLookupResource;
use App\Http\Resources\Api\Lookup\StoreLookupResource;
use App\Http\Resources\Api\Lookup\TreasuryLookupResource;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\SalesRepresentative;
use App\Models\Store;
use App\Models\Treasury;
use App\Services\ItemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LookupController extends Controller
{
    private const SALES_PERMISSIONS = [
        'sale.view',
        'sale.create',
        'sale.draft',
        'sale.confirm',
        'sale.update',
        'sale.swap_raw_materials',
    ];

    private const STOCK_TRANSFER_PERMISSIONS = [
        'stock_transfer.view',
        'stock_transfer.create',
        'stock_transfer.draft',
        'stock_transfer.confirm',
        'stock_transfer.update',
    ];

    protected ItemService $itemService;

    public function __construct(ItemService $itemService)
    {
        $this->itemService = $itemService;
    }

    /**
     * قائمة المخازن التشغيلية الخفيفة لعمليات البيع والبحث
     */
    public function stores(Request $request): JsonResponse
    {
        $this->authorizeLookup($request, array_merge(['store.view'], self::STOCK_TRANSFER_PERMISSIONS));

        $allowAllDestinations = $request->boolean('for_transfer_destination')
            && $this->userHasAnyPermission($request, self::STOCK_TRANSFER_PERMISSIONS);

        $forTransferSource = $request->boolean('for_transfer_source')
            && $this->userHasAnyPermission($request, self::STOCK_TRANSFER_PERMISSIONS);

        $user = $request->user();
        $scopedStoreId = $allowAllDestinations ? null : $user?->scopedStoreId();

        $scopedCostCenterIds = null;
        if ($forTransferSource && $scopedStoreId === null && $user?->scopedCostCenterId()) {
            $cc = CostCenter::find($user->scopedCostCenterId());
            $ccIds = $cc ? $cc->getSelfAndDescendantIds() : [$user->scopedCostCenterId()];
            if (Store::whereIn('cost_center_id', $ccIds)->exists()) {
                $scopedCostCenterIds = $ccIds;
            }
        }

        $stores = Store::query()
            ->when($scopedStoreId, fn ($q) => $q->where('id', $scopedStoreId))
            ->when($scopedCostCenterIds, fn ($q) => $q->whereIn('cost_center_id', $scopedCostCenterIds))
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn ($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN))
            )
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data'    => StoreLookupResource::collection($stores),
        ]);
    }

    /**
     * قائمة الأصناف التشغيلية للبحث والباركود والبيع السريع بدون تكاليف أو هوامش ربح
     */
    public function items(Request $request): AnonymousResourceCollection
    {
        $this->authorizeLookup($request, array_merge(['item.view'], self::STOCK_TRANSFER_PERMISSIONS));

        $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
        ], [
            'store_id.required' => 'عفواً، يجب تحديد المخزن أولاً قبل البدء بالبحث عن الأصناف.',
        ]);

        $filters = $request->only(['search', 'item_type', 'category_id', 'is_active', 'all']);
        $filters['for_sale'] = $request->boolean('for_sale');
        $filters['include_zero_batches'] = $request->boolean('include_zero_batches');

        if ($request->boolean('for_sale') && (bool) $request->user()?->stock_control) {
            $filters['only_in_stock'] = true;
        }

        $items = $this->itemService->searchWithStock($filters, (int) $request->store_id);

        return ItemLookupResource::collection($items);
    }

    /**
     * تحديث لحظي لخريطة كميات الأصناف المفتوحة في جدول المبيعات عند تبديل المخزن
     */
    public function itemsRefreshStock(RefreshStockRequest $request): JsonResponse
    {
        $this->authorizeLookup($request, array_merge(['item.view'], self::STOCK_TRANSFER_PERMISSIONS));

        $stockMap = $this->itemService->refreshStockLevels(
            (int) $request->validated()['store_id'],
            $request->validated()['item_ids']
        );

        return response()->json([
            'success' => true,
            'data'    => $stockMap,
        ]);
    }

    /**
     * قائمة العملاء التشغيلية لشاشة المبيعات بدون أرصدة أو حدود ائتمانية
     */
    public function customers(Request $request): JsonResponse
    {
        $this->authorizeLookup($request, ['customer.view']);

        $customers = Customer::query()
            ->with([
                'priceList',
                'salesRepresentative',
                // الموظف النشط فقط: غير النشط لا يدخل ترحيل الرواتب فلا تُخصم مشترياته
                'employee' => fn ($q) => $q->active()->select(['id', 'name', 'customer_id']),
            ])
            ->when(
                $request->filled('sales_representative_id'),
                fn ($q) => $q->where('sales_representative_id', $request->input('sales_representative_id'))
            )
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim((string) $request->input('search'));
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data'    => CustomerLookupResource::collection($customers),
        ]);
    }

    /**
     * قائمة الخزائن التشغيلية بدون أرصدة أو تفاصيل محاسبية
     */
    public function treasuries(Request $request): JsonResponse
    {
        $this->authorizeLookup($request, ['treasury.view']);

        $treasuries = Treasury::query()
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn ($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN))
            )
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data'    => TreasuryLookupResource::collection($treasuries),
        ]);
    }

    /**
     * قائمة البنوك التشغيلية بدون أرصدة أو أرقام حسابات أو آيبان
     */
    public function banks(Request $request): JsonResponse
    {
        $this->authorizeLookup($request, ['bank.view']);

        $banks = Bank::query()
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn ($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN))
            )
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data'    => BankLookupResource::collection($banks),
        ]);
    }

    /**
     * قائمة التصنيفات التشغيلية لكتالوج البيع السريع
     */
    public function categories(Request $request): AnonymousResourceCollection
    {
        $this->authorizeLookup($request, ['category.view']);

        $categories = Category::query()
            ->orderBy('path', 'asc')
            ->get();

        return CategoryLookupResource::collection($categories);
    }

    /**
     * قائمة مراكز التكلفة المسطحة للاستخدام في فواتير المبيعات والفلاتر
     */
    public function costCenters(Request $request): JsonResponse
    {
        $this->authorizeLookup($request, ['cost_center.view', 'dashboard.manager']);

        $scopedCostCenterId = $request->user()?->scopedCostCenterId();

        if ($scopedCostCenterId) {
            $costCenters = CostCenter::query()
                ->withCount('children')
                ->where('id', $scopedCostCenterId)
                ->get();

            return response()->json([
                'success' => true,
                'data'    => CostCenterLookupResource::collection($costCenters),
            ]);
        }

        $costCenters = CostCenter::query()
            ->withCount('children')
            ->when($request->boolean('active_only'), fn ($q) => $q->active())
            ->when($request->boolean('leaf_only'), fn ($q) => $q->doesntHave('children'))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim((string) $request->input('search'));
                $q->where(function ($sub) use ($search) {
                    $sub->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                });
            })
            ->orderBy('code')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => CostCenterLookupResource::collection($costCenters),
        ]);
    }

    /**
     * قائمة مناديب المبيعات التشغيلية لقوائم الاختيار ومعاينة العمولات بدون أرصدة
     */
    public function salesRepresentatives(Request $request): JsonResponse
    {
        $this->authorizeLookup($request, ['sales_representative.view']);

        $representatives = SalesRepresentative::query()
            ->when($request->boolean('active_only'), fn ($q) => $q->active())
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn ($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN))
            )
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim((string) $request->input('search'));
                $q->where(function ($sub) use ($search) {
                    $sub->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('territory', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => SalesRepresentativeLookupResource::collection($representatives),
        ]);
    }

    /**
     * التحقق من امتلاك المستخدم لإحدى صلاحيات القائمة المحددة (يحترم Gate::before لـ Super Admin)
     *
     * @param  array<int, string>  $permissions
     */
    private function userHasAnyPermission(Request $request, array $permissions): bool
    {
        $user = $request->user();
        if (!$user) {
            return false;
        }

        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * التحقق من امتلاك المستخدم لإحدى صلاحيات المبيعات أو صلاحية العرض الأصلية (يحترم Gate::before لـ Super Admin)
     *
     * @param  array<int, string>  $extraPermissions
     */
    private function authorizeLookup(Request $request, array $extraPermissions = []): void
    {
        $user = $request->user();
        if (!$user) {
            abort(401);
        }

        $allowed = array_unique(array_merge(self::SALES_PERMISSIONS, $extraPermissions));
        if ($this->userHasAnyPermission($request, $allowed)) {
            return;
        }

        abort(403, 'عفواً، لا تملك صلاحية استعراض هذه القائمة التشغيلية.');
    }
}
