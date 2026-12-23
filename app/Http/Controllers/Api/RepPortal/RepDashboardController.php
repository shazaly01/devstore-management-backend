<?php

namespace App\Http\Controllers\Api\RepPortal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureActiveSalesRepresentative;
use App\Services\RepPortal\RepPortalService;
use App\Services\RepPortal\RepReceiptDraftService;
use App\Services\RepPortal\RepSaleDraftService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * الشاشة الرئيسية وكشف الحساب الشخصي للمندوب على الجوال
 */
class RepDashboardController extends Controller
{
    public function __construct(
        protected RepPortalService $repPortalService,
        protected RepReceiptDraftService $receiptDraftService,
        protected RepSaleDraftService $saleDraftService
    ) {
    }

    /**
     * ملخص الشاشة الرئيسية للمندوب مع طرق التحصيل وإعدادات البيع المتاحة لحسابه
     */
    public function summary(Request $request): JsonResponse
    {
        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        return response()->json([
            'success' => true,
            'data'    => array_merge($this->repPortalService->dashboardSummary($rep), [
                'collection_methods' => $this->receiptDraftService->collectionMethods($request->user()),
                'sale_context'       => $this->saleDraftService->saleContext($request->user()),
            ]),
        ]);
    }

    /**
     * كشف حساب المندوب نفسه: عمولاته وتحصيلاته وسداداته
     */
    public function statement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date'   => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        $fromDate = !empty($validated['from_date']) ? Carbon::parse($validated['from_date'])->startOfDay() : null;
        $toDate = !empty($validated['to_date']) ? Carbon::parse($validated['to_date'])->endOfDay() : null;

        return response()->json([
            'success' => true,
            'data'    => $this->repPortalService->representativeStatement($rep, $fromDate, $toDate),
        ]);
    }
}
