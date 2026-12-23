<?php

namespace App\Http\Controllers\Api\RepPortal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureActiveSalesRepresentative;
use App\Http\Requests\RepPortal\PreviewRepSaleDraftRequest;
use App\Http\Requests\RepPortal\StoreRepSaleDraftRequest;
use App\Http\Requests\RepPortal\UpdateRepSaleDraftRequest;
use App\Http\Resources\Api\RepPortal\RepItemResource;
use App\Http\Resources\Api\RepPortal\RepSaleResource;
use App\Models\Sale;
use App\Services\RepPortal\RepPortalService;
use App\Services\RepPortal\RepSaleDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * طلبات المندوب من الجوال: مسودات فواتير بانتظار اعتماد مسؤول المبيعات
 */
class RepSaleController extends Controller
{
    public function __construct(
        protected RepPortalService $repPortalService,
        protected RepSaleDraftService $saleDraftService
    ) {
    }

    /**
     * كتالوج الأصناف بسعر العميل ورصيد مخزن المندوب
     */
    public function items(Request $request): AnonymousResourceCollection
    {
        $this->authorize('createAsRepresentative', Sale::class);

        $validated = $request->validate([
            'customer_id' => ['required', 'integer'],
            'search'      => ['nullable', 'string', 'max:100'],
        ]);

        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        return RepItemResource::collection(
            $this->saleDraftService->searchCatalog(
                $request->user(),
                $rep,
                (int) $validated['customer_id'],
                $validated['search'] ?? null
            )
        );
    }

    /**
     * طلباتي: المسودات المعلقة أولاً ثم المعتمدة
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status'   => ['nullable', 'in:draft,confirmed'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        return RepSaleResource::collection(
            $this->repPortalService->paginateSales($rep, $validated)
        );
    }

    /**
     * معاينة الطلب بأسعار الخادم وتنبيهاته قبل الإرسال
     */
    public function preview(PreviewRepSaleDraftRequest $request): JsonResponse
    {
        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        return response()->json([
            'success' => true,
            'data'    => $this->saleDraftService->preview($request->user(), $rep, $request->validated()),
        ]);
    }

    /**
     * عرض فاتورة من فواتير المندوب بسطورها (لشاشة التفاصيل والتعديل)
     */
    public function show(Sale $sale): JsonResponse
    {
        $this->authorize('viewAsRepresentative', $sale);

        return response()->json([
            'success' => true,
            'data'    => new RepSaleResource($sale->load($this->saleDraftService->saleRelations())),
        ]);
    }

    /**
     * إرسال مسودة فاتورة جديدة (نفس المعرّف لا يُنشئ فاتورة ثانية)
     */
    public function store(StoreRepSaleDraftRequest $request): JsonResponse
    {
        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        $result = $this->saleDraftService->create($request->user(), $rep, $request->validated());
        $sale = $result['sale']->load($this->saleDraftService->saleRelations());

        return response()->json([
            'success' => true,
            'message' => $result['created']
                ? 'تم إرسال الطلب لمسؤول المبيعات بانتظار الاعتماد.'
                : 'هذا الطلب مُرسل مسبقاً.',
            'data'    => new RepSaleResource($sale),
        ], $result['created'] ? 201 : 200);
    }

    /**
     * تعديل مسودة الفاتورة قبل اعتمادها
     */
    public function update(UpdateRepSaleDraftRequest $request, Sale $sale): JsonResponse
    {
        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        $updated = $this->saleDraftService->update($request->user(), $rep, $sale, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'تم تعديل الطلب.',
            'data'    => new RepSaleResource($updated->load($this->saleDraftService->saleRelations())),
        ]);
    }

    /**
     * حذف مسودة الفاتورة قبل اعتمادها
     */
    public function destroy(Sale $sale): JsonResponse
    {
        $this->authorize('manageAsRepresentative', $sale);

        $this->saleDraftService->delete($sale);

        return response()->json([
            'success' => true,
            'message' => 'تم حذف الطلب.',
        ]);
    }
}
