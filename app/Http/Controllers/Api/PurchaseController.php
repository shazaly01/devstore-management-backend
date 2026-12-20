<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Setting;
use App\Services\PurchaseService;
use App\Http\Requests\Purchase\StorePurchaseRequest;
use App\Http\Requests\Purchase\UpdatePurchaseRequest;
use App\Http\Resources\Api\PurchaseResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Exception;

class PurchaseController extends Controller
{
    protected $purchaseService;

    public function __construct(PurchaseService $purchaseService)
    {
        $this->purchaseService = $purchaseService;
        $this->authorizeResource(Purchase::class, 'purchase');
    }

    /**
     * استعراض قائمة فواتير المشتريات والمرتجع مع دعم الفلترة والتحميل المسبق للعلاقات
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $relations = [
            'store',
            'costCenter',
            'treasury',
            'bank',
            'currency',
            'supplier',
            'user',
            'confirmer',
            'items.purchase',
            'items.item.stocks',
            'items.item.units.unit',
            'items.itemUnit.unit',
        ];

        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $query = Purchase::with($relations);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($supplierQuery) use ($search) {
                        $supplierQuery->where('name', 'like', "%{$search}%");
                    });

                if (is_numeric($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        if ($request->filled('invoice_type')) {
            $query->where('invoice_type', $request->input('invoice_type'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $user = $request->user();

        if ($user?->scopedStoreId()) {
            $query->where('store_id', $user->scopedStoreId());
        } elseif ($request->filled('store_id')) {
            $query->where('store_id', $request->input('store_id'));
        }

        if ($user?->scopedCostCenterId()) {
            $query->where('cost_center_id', $user->scopedCostCenterId());
        } elseif ($request->filled('cost_center_id')) {
            $query->where('cost_center_id', $request->input('cost_center_id'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->input('supplier_id'));
        }

        $purchases = $query
            ->latest('invoice_date')
            ->latest('id')
            ->paginate(15);

        return PurchaseResource::collection($purchases);
    }

    /**
     * حفظ مستند مشتريات أو مرتجع جديد (مسودة أو ترحيل مباشر)
     */
    public function store(StorePurchaseRequest $request): JsonResponse
    {
        try {
            $purchase = $this->purchaseService->createPurchase(
                $request->validated(),
                $request->user()->id
            );

            $purchase->load(['store', 'costCenter', 'treasury', 'bank', 'currency', 'supplier', 'user', 'confirmer']);

            $message = $purchase->isDraft()
                ? 'تم حفظ فاتورة المشتريات في وضع المسودة بنجاح.'
                : 'تم حفظ مستند المشتريات وتحديث المخازن والقيود بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new PurchaseResource($purchase),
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
                'message' => 'فشلت عملية حفظ الفاتورة: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * عرض تفاصيل فاتورة مشتريات معينة مع كافة سطورها وعلاقاتها الشجرية والمالية (للتعديل والطباعة)
     */
    public function show(Request $request, Purchase $purchase): JsonResponse
    {
        $this->assertUserCanAccessPurchase($request, $purchase);

        $relations = [
            'items.purchase',
            'items.item.stocks',
            'items.item.units.unit',
            'items.itemUnit.unit',
            'store',
            'costCenter',
            'treasury',
            'bank',
            'currency',
            'supplier',
            'parentInvoice',
            'journalEntry',
            'user',
            'confirmer',
        ];

        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $purchase->load($relations);

        return response()->json([
            'success' => true,
            'data'    => new PurchaseResource($purchase),
        ]);
    }

    /**
     * تعديل وتحديث فاتورة المشتريات القائمة (مسودة أو مؤكدة) وعكس/تحديث الأثر المخزني والمالي وفق حالتها
     */
    public function update(UpdatePurchaseRequest $request, Purchase $purchase): JsonResponse
    {
        $this->assertUserCanAccessPurchase($request, $purchase);

        try {
            $updatedPurchase = $this->purchaseService->updatePurchase(
                $purchase,
                $request->validated(),
                $request->user()->id
            );

            $updatedPurchase->load(['store', 'costCenter', 'treasury', 'bank', 'currency', 'supplier', 'user', 'confirmer']);

            $message = $updatedPurchase->isDraft()
                ? 'تم تحديث مسودة المشتريات بنجاح.'
                : 'تم تحديث الفاتورة وإعادة موازنة المخازن والقيود بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new PurchaseResource($updatedPurchase),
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
                'message' => 'فشلت عملية التحديث: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * اعتماد وترحيل فاتورة موجودة في وضع المسودة بصلاحية مستقلة (purchase.confirm)
     */
    public function confirm(Request $request, Purchase $purchase): JsonResponse
    {
        $this->authorize('confirm', $purchase);
        $this->assertUserCanAccessPurchase($request, $purchase);

        $validated = $request->validate([
            'update_pricing' => ['nullable', 'boolean'],
        ]);

        $updatePricing = array_key_exists('update_pricing', $validated) && $validated['update_pricing'] !== null
            ? (bool) $validated['update_pricing']
            : null;

        try {
            $confirmedPurchase = $this->purchaseService->confirmPurchase(
                $purchase,
                $request->user()->id,
                $updatePricing
            );

            $confirmedPurchase->load(['store', 'costCenter', 'treasury', 'bank', 'currency', 'supplier', 'user', 'confirmer']);

            return response()->json([
                'success' => true,
                'message' => 'تم اعتماد وترحيل فاتورة المشتريات وتحديث المخازن والقيود بنجاح.',
                'data'    => new PurchaseResource($confirmedPurchase),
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
                'message' => 'فشلت عملية اعتماد الفاتورة: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * الحذف الأرشيفي للفاتورة وعكس كافة حركاتها المخزنية والمالية من دفاتر اليومية (إن كانت مؤكدة)
     */
    public function destroy(Request $request, Purchase $purchase): JsonResponse
    {
        $this->assertUserCanAccessPurchase($request, $purchase);

        try {
            $wasDraft = $purchase->isDraft();

            $this->purchaseService->deletePurchase($purchase);

            $message = $wasDraft
                ? 'تم حذف مسودة المشتريات بنجاح.'
                : 'تم حذف مستند المشتريات وعكس كافة حركاته المخزنية والمالية بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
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
                'message' => 'فشلت عملية الحذف: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * منع موظف الفرع المربوط بمركز تكلفة أو مخزن من الوصول لفواتير مشتريات فرع/مخزن آخر
     */
    private function assertUserCanAccessPurchase(Request $request, Purchase $purchase): void
    {
        $user = $request->user();
        $userCostCenterId = $user?->scopedCostCenterId();
        if ($userCostCenterId && (int) $purchase->cost_center_id !== $userCostCenterId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى فواتير تابعة لمركز تكلفة آخر.');
        }

        $userStoreId = $user?->scopedStoreId();
        if ($userStoreId && (int) $purchase->store_id !== $userStoreId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى فواتير تابعة لمخزن آخر.');
        }
    }
}