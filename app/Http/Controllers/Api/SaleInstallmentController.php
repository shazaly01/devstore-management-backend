<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Installment\CollectInstallmentRequest;
use App\Http\Resources\Api\SaleInstallmentResource;
use App\Http\Resources\Api\VoucherResource;
use App\Models\SaleInstallment;
use App\Services\InstallmentService;
use App\Services\WeeklyDebtReportPdfService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SaleInstallmentController extends Controller
{
    public function __construct(
        protected InstallmentService $installmentService
    ) {}

    /**
     * استعراض قائمة الأقساط المجدولة مع الفلترة حسب التبويب (اليوم، المتأخرات، القادمة، المسددة، الكل)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SaleInstallment::class);

        $filters = $request->all();
        $user = $request->user();
        if ($user?->scopedCostCenterId()) {
            $filters['cost_center_id'] = $user->scopedCostCenterId();
        }
        if ($user?->scopedStoreId()) {
            $filters['store_id'] = $user->scopedStoreId();
        }

        $perPage = (int) $request->input('per_page', 15);
        $installments = $this->installmentService->getPaginatedInstallments($filters, $perPage);

        return SaleInstallmentResource::collection($installments);
    }

    /**
     * جلب ملخص بطاقات المؤشرات السريعة (مستحق اليوم، المتأخرات، القادمة خلال 7 أيام، إجمالي المفتوح)
     */
    public function summary(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SaleInstallment::class);

        $user = $request->user();
        $summary = $this->installmentService->getDashboardSummary(
            $request->query('date'),
            $user?->scopedCostCenterId(),
            $user?->scopedStoreId()
        );

        return response()->json([
            'success' => true,
            'data'    => $summary,
        ]);
    }

    /**
     * تقرير المديونيات الأسبوعي المجمّع لكل عميل في سطر واحد (تقرير يوم السبت)
     */
    public function weeklyDebtReport(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SaleInstallment::class);

        $filters = $request->all();
        $user = $request->user();
        if ($user?->scopedCostCenterId()) {
            $filters['cost_center_id'] = $user->scopedCostCenterId();
        }
        if ($user?->scopedStoreId()) {
            $filters['store_id'] = $user->scopedStoreId();
        }

        $report = $this->installmentService->getWeeklyDebtReport($filters);

        return response()->json([
            'success' => true,
            'data'    => $report,
        ]);
    }

    /**
     * تقرير المديونيات الأسبوعي كملف PDF لكل العملاء ضمن نطاق المستخدم (يتجاهل البحث حتى لا يُرسل ناقصاً)
     */
    public function weeklyDebtReportPdf(Request $request, WeeklyDebtReportPdfService $pdfService): Response
    {
        Gate::authorize('viewAny', SaleInstallment::class);

        $user = $request->user();
        $report = $this->installmentService->getWeeklyDebtReport([
            'cost_center_id' => $user?->scopedCostCenterId(),
            'store_id'       => $user?->scopedStoreId(),
        ]);

        return response($pdfService->render($report), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="weekly-installments-' . $report['report_date'] . '.pdf"',
            'Cache-Control'       => 'no-store, private',
        ]);
    }

    /**
     * جلب الأقساط المفتوحة المستحقة على عميل محدد مرتبة حسب الأقدمية (FIFO)
     */
    public function byCustomer(Request $request, int $customerId): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SaleInstallment::class);

        $user = $request->user();
        $ccId = $user?->scopedCostCenterId();
        $storeId = $user?->scopedStoreId();

        $installments = SaleInstallment::with(['sale', 'customer'])
            ->where('customer_id', $customerId)
            ->when($ccId || $storeId, function ($q) use ($ccId, $storeId) {
                $q->whereHas('sale', function ($sq) use ($ccId, $storeId) {
                    if ($ccId) {
                        $sq->where('cost_center_id', $ccId);
                    }
                    if ($storeId) {
                        $sq->where('store_id', $storeId);
                    }
                });
            })
            ->unpaid()
            ->orderBy('due_date')
            ->orderBy('sale_id')
            ->orderBy('installment_number')
            ->get();

        return SaleInstallmentResource::collection($installments);
    }

    /**
     * عرض تفاصيل قسط محدد مع سجل سندات القبض المرتبطة بتسويته
     */
    public function show(Request $request, SaleInstallment $installment): JsonResponse
    {
        Gate::authorize('view', $installment);

        $installment->load(['sale', 'customer', 'payments.voucher']);
        $user = $request->user();
        if ($user?->scopedCostCenterId() && (int) $installment->sale?->cost_center_id !== $user->scopedCostCenterId()) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى أقساط تابعة لمركز تكلفة آخر.');
        }
        if ($user?->scopedStoreId() && (int) $installment->sale?->store_id !== $user->scopedStoreId()) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى أقساط تابعة لمخزن آخر.');
        }

        return response()->json([
            'success' => true,
            'data'    => new SaleInstallmentResource($installment),
        ]);
    }

    /**
     * تحصيل قسط محدد وتوليد سند قبض رسمي وقيد محاسبي مزدوج في الخلفية
     */
    public function collect(CollectInstallmentRequest $request, SaleInstallment $installment): JsonResponse
    {
        try {
            $result = $this->installmentService->collectInstallment(
                $installment,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم تحصيل القسط وإصدار سند القبض والقيد المحاسبي بنجاح.',
                'data'    => [
                    'installment'                => new SaleInstallmentResource($result['installment']),
                    'voucher'                    => new VoucherResource($result['voucher']),
                    'settled_installments_count' => $result['settled_installments_count'],
                ],
            ], 201);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية تحصيل القسط: ' . $e->getMessage(),
            ], 500);
        }
    }
}