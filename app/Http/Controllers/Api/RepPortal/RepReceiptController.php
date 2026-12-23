<?php

namespace App\Http\Controllers\Api\RepPortal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureActiveSalesRepresentative;
use App\Http\Requests\RepPortal\StoreRepReceiptDraftRequest;
use App\Http\Requests\RepPortal\UpdateRepReceiptDraftRequest;
use App\Http\Resources\Api\RepPortal\RepVoucherResource;
use App\Models\Voucher;
use App\Services\RepPortal\RepPortalService;
use App\Services\RepPortal\RepReceiptDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * تحصيلات المندوب من الجوال: مسودات بانتظار تأكيد المحاسب
 */
class RepReceiptController extends Controller
{
    public function __construct(
        protected RepPortalService $repPortalService,
        protected RepReceiptDraftService $receiptDraftService
    ) {
    }

    /**
     * تحصيلاتي: المسودات المعلقة أولاً ثم المؤكدة
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status'   => ['nullable', 'in:draft,confirmed'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        return RepVoucherResource::collection(
            $this->repPortalService->paginateReceipts($rep, $validated)
        );
    }

    /**
     * عرض تحصيل واحد من تحصيلات المندوب (لشاشة التعديل)
     */
    public function show(Voucher $voucher): JsonResponse
    {
        $this->authorize('viewAsRepresentative', $voucher);

        return response()->json([
            'success' => true,
            'data'    => new RepVoucherResource($voucher->load(['subLedger', 'targetSale:id,invoice_number'])),
        ]);
    }

    /**
     * إرسال مسودة تحصيل جديدة (نفس المعرّف لا يُنشئ مسودة ثانية)
     */
    public function store(StoreRepReceiptDraftRequest $request): JsonResponse
    {
        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        $result = $this->receiptDraftService->create($request->user(), $rep, $request->validated());
        $voucher = $result['voucher']->load(['subLedger', 'targetSale:id,invoice_number']);

        return response()->json([
            'success' => true,
            'message' => $result['created']
                ? 'تم إرسال التحصيل للمحاسب بانتظار التأكيد.'
                : 'هذا التحصيل مُرسل مسبقاً.',
            'data'    => new RepVoucherResource($voucher),
        ], $result['created'] ? 201 : 200);
    }

    /**
     * تعديل مسودة التحصيل قبل تأكيد المحاسب
     */
    public function update(UpdateRepReceiptDraftRequest $request, Voucher $voucher): JsonResponse
    {
        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        $updated = $this->receiptDraftService->update($request->user(), $rep, $voucher, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'تم تعديل التحصيل.',
            'data'    => new RepVoucherResource($updated->load(['subLedger', 'targetSale:id,invoice_number'])),
        ]);
    }

    /**
     * حذف مسودة التحصيل قبل تأكيدها
     */
    public function destroy(Voucher $voucher): JsonResponse
    {
        $this->authorize('manageAsRepresentative', $voucher);

        $this->receiptDraftService->delete($voucher);

        return response()->json([
            'success' => true,
            'message' => 'تم حذف التحصيل.',
        ]);
    }
}
