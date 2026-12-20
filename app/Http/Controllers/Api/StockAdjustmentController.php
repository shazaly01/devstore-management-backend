<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockAdjustment\StoreStockAdjustmentRequest;
use App\Http\Requests\StockAdjustment\UpdateStockAdjustmentRequest;
use App\Http\Resources\Api\StockAdjustmentResource;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Services\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Exception;

class StockAdjustmentController extends Controller
{
    protected StockAdjustmentService $adjustmentService;

    public function __construct(StockAdjustmentService $adjustmentService)
    {
        $this->adjustmentService = $adjustmentService;

        // تطبيق حماية الصلاحيات المعتمدة على Spatie عبر الـ Policy تلقائياً على مستوى المصادر
        $this->authorizeResource(StockAdjustment::class, 'stock_adjustment');
    }

    /**
     * عرض قائمة مستندات التسوية الجردية المسجلة بالمنظومة مع التصفح الموحد
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $relations = ['store', 'user', 'journalEntry', 'items.item', 'items.itemUnit.unit'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->input('store_id') : null);

        // شحن الأصناف ومصفوفة وحداتها الجديدة مسبقاً لحماية الخادم من استعلامات N+1 داخل الـ Resource
        $adjustments = StockAdjustment::with($relations)
            ->when($effectiveStoreId, fn ($q) => $q->where('store_id', $effectiveStoreId))
            ->latest('adjustment_date')
            ->paginate(15);

        return StockAdjustmentResource::collection($adjustments);
    }

    /**
     * تنظيم وحفظ مستند تسوية جردية جديد وتوليد حركاته الكمية وقيوده المالية فوراً
     */
    public function store(StoreStockAdjustmentRequest $request): JsonResponse
    {
        try {
            $adjustment = $this->adjustmentService->createAdjustment(
                $request->validated(),
                $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم تسجيل مستند التسوية الجردية وتحديث الكميات اللحظية والقيود بنجاح.',
                'data'    => new StockAdjustmentResource($adjustment)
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
                'message' => 'فشلت عملية حفظ التسوية الجردية: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * عرض تفاصيل مستند تسوية جردية محدد مع أسطر الأصناف والفروقات وعلاقة العبور الجديدة
     */
    public function show(Request $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        $relations = ['items.item', 'items.itemUnit.unit', 'store', 'user', 'journalEntry'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $stockAdjustment->load($relations);

        return response()->json([
            'success' => true,
            'data'    => new StockAdjustmentResource($stockAdjustment)
        ]);
    }

    /**
     * تعديل مستند تسوية جردية قائم (متاح في نفس اليوم فقط ويتم حظره تاريخياً عبر الـ Service)
     */
    public function update(UpdateStockAdjustmentRequest $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        try {
            $updatedAdjustment = $this->adjustmentService->updateAdjustment(
                $stockAdjustment,
                $request->validated(),
                $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم تحديث مستند التسوية الجردية وإعادة احتساب الأرصدة المخزنية والقيود المحاسبية بنجاح.',
                'data'    => new StockAdjustmentResource($updatedAdjustment)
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
                'message' => $e->getMessage()
            ], 422);
        }
    }

    /**
     * حذف مستند التسوية الجردية ناعماً وعكس كامل حركاته وأثره المالي من شجرة الحسابات فوراً
     */
    public function destroy(Request $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        try {
            $this->adjustmentService->deleteAdjustment($stockAdjustment);

            return response()->json([
                'success' => true,
                'message' => 'تم حذف مستند التسوية الجردية وعكس أثره المالي والمخزني من المنظومة بنجاح.'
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
                'message' => 'فشلت عملية حذف مستند التسوية: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * منع المستخدم المقيّد بمخزن من الوصول لتسويات جردية تابعة لمخزن آخر
     */
    private function assertUserCanAccessAdjustment(Request $request, StockAdjustment $stockAdjustment): void
    {
        $scopedStoreId = $request->user()?->scopedStoreId();
        if ($scopedStoreId && (int) $stockAdjustment->store_id !== $scopedStoreId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى تسوية جردية تابعة لمخزن آخر.');
        }
    }
}