<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Services\VoucherService;
use App\Http\Requests\Voucher\StoreVoucherRequest;
use App\Http\Requests\Voucher\UpdateVoucherRequest;
use App\Http\Resources\Api\VoucherResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Exception;

class VoucherController extends Controller
{
    protected $voucherService;

    public function __construct(VoucherService $voucherService)
    {
        $this->voucherService = $voucherService;
        $this->authorizeResource(Voucher::class, 'voucher');
    }

    /**
     * استعراض قائمة السندات المالية الموحدة مع تفعيل التصفية والفلترة الذكية الممررة من الواجهة
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->all();
        $user = $request->user();

        $canViewPayment = $user?->can('payment_voucher.view') ?? false;
        $canViewReceipt = $user?->can('receipt_voucher.view') ?? false;
        $requestedType = $filters['voucher_type'] ?? null;

        if ($requestedType === 'payment' && !$canViewPayment) {
            abort(403, 'عفواً، لا تملك صلاحية استعراض سندات الصرف.');
        }

        if ($requestedType === 'receipt' && !$canViewReceipt) {
            abort(403, 'عفواً، لا تملك صلاحية استعراض سندات القبض.');
        }

        if (!$requestedType) {
            $allowedTypes = [];
            if ($canViewPayment) {
                $allowedTypes[] = 'payment';
            }
            if ($canViewReceipt) {
                $allowedTypes[] = 'receipt';
            }
            $filters['allowed_voucher_types'] = $allowedTypes;
        }

        if ($user?->scopedCostCenterId()) {
            $filters['cost_center_id'] = $user->scopedCostCenterId();
        }
        if ($user?->scopedTreasuryId()) {
            $filters['scoped_treasury_id'] = $user->scopedTreasuryId();
        }
        if ($user?->scopedBankId()) {
            $filters['scoped_bank_id'] = $user->scopedBankId();
        }

        // استقبال كائن الطلب وتفويض الفلترة والبحث لطبقة الـ Service
        $vouchers = $this->voucherService->getPaginatedVouchers($filters, 15);

        return VoucherResource::collection($vouchers);
    }

    /**
     * تنظيم وحفظ سند مالي جديد وتوليد قيوده وحركاتها فورا
     */
    public function store(StoreVoucherRequest $request): JsonResponse
    {
        try {
            $voucher = $this->voucherService->createVoucher(
                $request->validated(),
                $request->user()->id
            );

            $message = $voucher->isDraft()
                ? 'تم حفظ مسودة السند المالي بنجاح دون التأثير على الأرصدة أو القيود اليومية، بانتظار المراجعة والاعتماد.'
                : 'تم حفظ السند المالي وتوليد القيود الحسابية المرتبطة به بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new VoucherResource($voucher)
            ], 201);

        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية حفظ السند المالي: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * عرض تفاصيل سند مالي مفرد مع روابط حساباته العامة والمساعدة
     */
    public function show(Request $request, Voucher $voucher): JsonResponse
    {
        $this->assertUserCanAccessVoucher($request, $voucher);

        // ترطيب السند المفرد بالعلاقات التحليلية المساعدة للنقدية فوراً
        $voucher->load(['account', 'costCenter', 'salesRepresentative', 'fundAccount', 'treasury', 'bank', 'subLedger', 'user', 'confirmer', 'journalEntry']);

        return response()->json([
            'success' => true,
            'data'    => new VoucherResource($voucher)
        ]);
    }

    /**
     * تعديل السند المالي القائم وإعادة هيكلة وموازنة حركاته الحسابية
     */
    public function update(UpdateVoucherRequest $request, Voucher $voucher): JsonResponse
    {
        $this->assertUserCanAccessVoucher($request, $voucher);

        try {
            $updatedVoucher = $this->voucherService->updateVoucher(
                $voucher,
                $request->validated(),
                $request->user()->id
            );

            $message = $updatedVoucher->isDraft()
                ? 'تم تحديث مسودة السند المالي بنجاح.'
                : 'تم تحديث السند المالي وإعادة موازنة وترحيل القيود المالية بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new VoucherResource($updatedVoucher)
            ]);

        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية تحديث السند المالي: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * حذف المستند وعكس الأثر المالي من دفاتر اليومية فوراً
     */
    public function destroy(Request $request, Voucher $voucher): JsonResponse
    {
        $this->assertUserCanAccessVoucher($request, $voucher);

        try {
            $wasDraft = $voucher->isDraft();
            $this->voucherService->deleteVoucher($voucher);

            return response()->json([
                'success' => true,
                'message' => $wasDraft
                    ? 'تم حذف مسودة السند المالي بنجاح.'
                    : 'تم حذف السند المالي الموحد وعكس أثره المحاسبي من النظام بالكامل.'
            ]);

        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية حذف السند: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * اعتماد وترحيل مسودة سند مالي إلى سند مؤكد وتوليد قيده المحاسبي
     */
    public function confirm(Request $request, Voucher $voucher): JsonResponse
    {
        $this->authorize('confirm', $voucher);
        $this->assertUserCanAccessVoucher($request, $voucher);

        try {
            $confirmedVoucher = $this->voucherService->confirmVoucher($voucher, $request->user()->id);

            return response()->json([
                'success' => true,
                'message' => 'تم اعتماد وترحيل السند المالي وتوليد القيد المحاسبي بنجاح.',
                'data'    => new VoucherResource($confirmedVoucher),
            ]);
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية اعتماد السند المالي: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * منع موظف الفرع المربوط بمركز تكلفة أو خزنة أو بنك من الوصول لسندات فرع/خزنة/بنك آخر
     */
    private function assertUserCanAccessVoucher(Request $request, Voucher $voucher): void
    {
        $user = $request->user();
        $userCostCenterId = $user?->scopedCostCenterId();
        if ($userCostCenterId && (int) $voucher->cost_center_id !== $userCostCenterId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى سندات تابعة لمركز تكلفة آخر.');
        }

        if ($voucher->payment_method === 'cash' && $user?->scopedTreasuryId() && (int) $voucher->treasury_id !== $user->scopedTreasuryId()) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى سندات نقدية تابعة لخزينة أخرى.');
        }

        if ($voucher->payment_method === 'bank' && $user?->scopedBankId() && (int) $voucher->bank_id !== $user->scopedBankId()) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى سندات بنكية تابعة لحساب بنكي آخر.');
        }
    }
}
