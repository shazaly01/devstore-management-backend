<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DashboardFilterRequest;
use App\Models\CostCenter;
use App\Models\Store;
use App\Services\DashboardService;
use App\Services\FinancialDashboardService;
use App\Policies\DashboardPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    protected DashboardService $dashboardService;
    protected FinancialDashboardService $financialDashboardService;

    /**
     * حقن الخدمتين (اللوجستية والمالية) ذرياً لتطبيق الفصل النظيف للمسؤوليات
     */
    public function __construct(
        DashboardService $dashboardService,
        FinancialDashboardService $financialDashboardService
    ) {
        $this->dashboardService = $dashboardService;
        $this->financialDashboardService = $financialDashboardService;
    }

    /**
     * معالجة طلب جلب مؤشرات وإحصائيات الإدارة الشاملة (مالي ولوجستي ومخزني)
     */
    public function getStats(DashboardFilterRequest $request): JsonResponse
    {
        // 1. التحقق المعماري الصارم من الصلاحية الموحدة الجديدة لحماية لوحة التحكم للمدير
        Gate::authorize('manager', DashboardPolicy::class);

        $validatedData = $request->validated();

        // 2. حسم نطاق مركز التكلفة (إلزامي للمستخدم المقيّد، واختياري للمدير غير المقيّد)
        [$costCenterIds, $costCenterStoreIds, $costCenterMeta] = $this->resolveCostCenterScope($request, $validatedData);

        $serviceFilters = $validatedData;
        $serviceFilters['cost_center_ids'] = $costCenterIds;
        $serviceFilters['cost_center_store_ids'] = $costCenterStoreIds;
        unset($serviceFilters['cost_center_id']);

        // 3. جلب المؤشرات اللوجستية والمخزنية (أمتار، حد طلب، أحجام فواتير)
        $logisticStats = $this->dashboardService->getManagerStats($serviceFilters);

        // 4. جلب المؤشرات والتقارير المالية المخصصة (مصروفات، عملاء، مصممين)
        $financialStats = $this->financialDashboardService->getFinancialStats($serviceFilters);

        // 5. دمج المخرجات بسلاسة تامة لتوليد الاستجابة النهائية الموحدة للمدير
        $unifiedStats = array_merge($logisticStats, [
            'cost_center'       => $costCenterMeta,
            'expenses_summary'  => $financialStats['expenses_data'],
            'customers_summary' => $financialStats['customers_data'],
            'designers_summary' => $financialStats['designers_data'],
        ]);

        return response()->json([
            'success' => true,
            'status'  => 200,
            'data'    => $unifiedStats,
        ], 200);
    }

    /**
     * حسم معرفات مركز التكلفة (المركز وفروعه الشجرية) والمخازن التابعة له وبيانات العرض
     *
     * @param  array<string, mixed>  $validatedData
     * @return array{0: array<int, int>|null, 1: array<int, int>|null, 2: array<string, mixed>|null}
     */
    private function resolveCostCenterScope(DashboardFilterRequest $request, array $validatedData): array
    {
        $scopedCostCenterId = $request->user()?->scopedCostCenterId();

        if ($scopedCostCenterId !== null) {
            $costCenter = CostCenter::find($scopedCostCenterId);
            $costCenterIds = $costCenter ? $costCenter->getSelfAndDescendantIds() : [$scopedCostCenterId];
            $storeIds = Store::whereIn('cost_center_id', $costCenterIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return [
                $costCenterIds,
                $storeIds,
                [
                    'id'                  => $costCenter ? (int) $costCenter->id : $scopedCostCenterId,
                    'code'                => $costCenter?->code,
                    'name'                => $costCenter?->name ?? ('#' . $scopedCostCenterId),
                    'is_locked'           => true,
                    'linked_stores_count' => count($storeIds),
                ],
            ];
        }

        if (empty($validatedData['cost_center_id'])) {
            return [null, null, null];
        }

        $costCenter = CostCenter::findOrFail((int) $validatedData['cost_center_id']);
        $costCenterIds = $costCenter->getSelfAndDescendantIds();
        $storeIds = Store::whereIn('cost_center_id', $costCenterIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            $costCenterIds,
            $storeIds,
            [
                'id'                  => (int) $costCenter->id,
                'code'                => $costCenter->code,
                'name'                => $costCenter->name,
                'is_locked'           => false,
                'linked_stores_count' => count($storeIds),
            ],
        ];
    }
}
