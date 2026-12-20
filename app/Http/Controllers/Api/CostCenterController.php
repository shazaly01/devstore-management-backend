<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CostCenter\StoreCostCenterRequest;
use App\Http\Requests\CostCenter\UpdateCostCenterRequest;
use App\Http\Resources\Api\CostCenterResource;
use App\Models\CostCenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CostCenterController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(CostCenter::class, 'cost_center');
    }

    /**
     * عرض مراكز التكلفة (شجرياً افتراضياً، أو مسطحاً مع فلاتر اختيارية للقوائم المنسدلة)
     */
    public function index(Request $request): JsonResponse
    {
        $scopedCostCenterId = $request->user()?->scopedCostCenterId();

        if ($scopedCostCenterId) {
            $costCenters = CostCenter::query()
                ->withCount('children')
                ->with('parent')
                ->where('id', $scopedCostCenterId)
                ->get();

            return response()->json([
                'success' => true,
                'data'    => CostCenterResource::collection($costCenters),
            ]);
        }

        $isFlat = $request->boolean('flat')
            || $request->boolean('leaf_only')
            || $request->filled('search');

        $query = CostCenter::query()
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
            ->orderBy('code');

        if ($isFlat) {
            $costCenters = $query->with('parent')->get();
        } else {
            $costCenters = $query
                ->whereNull('parent_id')
                ->with('childrenRecursive')
                ->get();
        }

        return response()->json([
            'success' => true,
            'data'    => CostCenterResource::collection($costCenters),
        ]);
    }

    /**
     * إنشاء مركز تكلفة جديد
     */
    public function store(StoreCostCenterRequest $request): JsonResponse
    {
        $costCenter = CostCenter::create($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء مركز التكلفة بنجاح.',
            'data'    => new CostCenterResource($costCenter->load('parent')->loadCount('children')),
        ], 201);
    }

    /**
     * عرض تفاصيل مركز تكلفة محدد مع فروعه
     */
    public function show(Request $request, CostCenter $costCenter): JsonResponse
    {
        $this->assertUserCanAccessCostCenter($request, $costCenter);

        return response()->json([
            'success' => true,
            'data'    => new CostCenterResource(
                $costCenter->load(['parent', 'childrenRecursive'])->loadCount('children')
            ),
        ]);
    }

    /**
     * تحديث بيانات مركز تكلفة قائم
     */
    public function update(UpdateCostCenterRequest $request, CostCenter $costCenter): JsonResponse
    {
        $this->assertUserCanAccessCostCenter($request, $costCenter);

        $costCenter->update($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث بيانات مركز التكلفة بنجاح.',
            'data'    => new CostCenterResource(
                $costCenter->load(['parent', 'children'])->loadCount('children')
            ),
        ]);
    }

    /**
     * حذف مركز تكلفة ناعماً مع منع الحذف عند وجود فروع أو حركات مرتبطة
     */
    public function destroy(Request $request, CostCenter $costCenter): JsonResponse
    {
        $this->assertUserCanAccessCostCenter($request, $costCenter);

        if ($costCenter->hasChildren()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف مركز تكلفة رئيسي يحتوي على مراكز فرعية تابعة له.',
            ], 422);
        }

        if ($costCenter->hasLinkedTransactions()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف مركز التكلفة لارتباطه بقيود مالية أو مستندات مسجلة في النظام.',
            ], 422);
        }

        $costCenter->delete();

        return response()->json([
            'success' => true,
            'message' => 'تم حذف مركز التكلفة بنجاح.',
        ]);
    }

    /**
     * منع المستخدم المقيّد بمركز تكلفة من الوصول أو تعديل مركز تكلفة آخر
     */
    private function assertUserCanAccessCostCenter(Request $request, CostCenter $costCenter): void
    {
        $scopedCostCenterId = $request->user()?->scopedCostCenterId();
        if ($scopedCostCenterId && (int) $costCenter->id !== $scopedCostCenterId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى مركز تكلفة آخر.');
        }
    }
}
