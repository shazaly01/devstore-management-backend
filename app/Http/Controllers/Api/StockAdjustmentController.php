<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockAdjustment\ConfirmStockAdjustmentRequest;
use App\Http\Requests\StockAdjustment\StoreStockAdjustmentRequest;
use App\Http\Requests\StockAdjustment\UpdateStockAdjustmentRequest;
use App\Http\Requests\StockAdjustment\UpsertStockAdjustmentDraftItemRequest;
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
        $relations = ['store', 'user', 'confirmedBy', 'journalEntry', 'items.item.stocks', 'items.item.units.unit', 'items.itemUnit.unit'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? (int) $request->input('store_id') : null);

        // شحن الأصناف ومصفوفة وحداتها الجديدة مسبقاً لحماية الخادم من استعلامات N+1 داخل الـ Resource
        $adjustments = StockAdjustment::with($relations)
            ->when($effectiveStoreId, fn ($q) => $q->where('store_id', $effectiveStoreId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->latest('adjustment_date')
            ->latest('id')
            ->paginate((int) $request->get('per_page', 15));

        return StockAdjustmentResource::collection($adjustments);
    }

    /**
     * تنظيم وحفظ مستند تسوية جردية جديد (مسودة أو مؤكد وتوليد حركاته وقيوده فوراً)
     */
    public function store(StoreStockAdjustmentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $isDraft = ($validated['status'] ?? StockAdjustment::STATUS_CONFIRMED) === StockAdjustment::STATUS_DRAFT;

        $this->authorize($isDraft ? 'createDraft' : 'createConfirmed', StockAdjustment::class);

        try {
            $adjustment = $this->adjustmentService->createAdjustment(
                $validated,
                $request->user()->id
            );

            $message = $isDraft
                ? 'تم حفظ مسودة الجرد بنجاح دون التأثير على المخزون أو القيود.'
                : 'تم تسجيل مستند التسوية الجردية وتحديث الكميات اللحظية والقيود بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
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

        $relations = ['items.item.stocks', 'items.item.units.unit', 'items.itemUnit.unit', 'store', 'user', 'confirmedBy', 'journalEntry'];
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

        $validated = $request->validated();
        if ($stockAdjustment->isDraft() && ($validated['status'] ?? null) === StockAdjustment::STATUS_CONFIRMED) {
            $this->authorize('confirm', $stockAdjustment);
        }

        try {
            $updatedAdjustment = $this->adjustmentService->updateAdjustment(
                $stockAdjustment,
                $validated,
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
     * جلب مسودة التسوية الجردية المفتوحة للمخزن أو إنشاء واحدة جديدة لجلسة الجرد السريع
     */
    public function activeDraft(Request $request): JsonResponse
    {
        $this->authorize('createDraft', StockAdjustment::class);

        $draft = $this->adjustmentService->getOrCreateActiveDraft(
            $this->resolveQuickCountStoreId($request),
            (int) $request->user()->id
        );

        return response()->json([
            'success' => true,
            'data'    => new StockAdjustmentResource($draft),
        ]);
    }

    /**
     * قراءة مسودة التسوية الجارية للمخزن دون إنشاء أي مستند (data = null عند عدم وجود جرد جارٍ)
     */
    public function currentDraft(Request $request): JsonResponse
    {
        $this->authorize('createDraft', StockAdjustment::class);

        $draft = $this->adjustmentService->findActiveDraft($this->resolveQuickCountStoreId($request));

        return response()->json([
            'success' => true,
            'data'    => $draft ? new StockAdjustmentResource($draft) : null,
        ]);
    }

    /**
     * حفظ عدّ صنف في مسودة التسوية الجارية للمخزن، وفتح المسودة تلقائياً مع أول صنف
     */
    public function saveItemToActiveDraft(UpsertStockAdjustmentDraftItemRequest $request): JsonResponse
    {
        // نفس صلاحية حفظ بقية الأصناف في المسودة حتى لا يتوقف المستخدم بعد أول صنف
        $this->authorize('update', new StockAdjustment(['status' => StockAdjustment::STATUS_DRAFT]));

        $storeId = $this->resolveQuickCountStoreId($request);

        try {
            $updated = $this->adjustmentService->saveItemToActiveDraft(
                $storeId,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم حفظ عدّ الصنف في مسودة الجرد بنجاح.',
                'data'    => new StockAdjustmentResource($updated),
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
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * حفظ أو تحديث أو جمع عدّ صنف واحد داخل مسودة التسوية الجردية مع لقطة الرصيد الدفتري
     */
    public function upsertDraftItem(UpsertStockAdjustmentDraftItemRequest $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $this->authorize('update', $stockAdjustment);
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        try {
            $updated = $this->adjustmentService->upsertDraftItem(
                $stockAdjustment,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم حفظ عدّ الصنف في مسودة الجرد بنجاح.',
                'data'    => new StockAdjustmentResource($updated),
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
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * حذف سطر صنف محدد من مسودة التسوية الجردية
     */
    public function removeDraftItem(Request $request, StockAdjustment $stockAdjustment, int $line): JsonResponse
    {
        $this->authorize('update', $stockAdjustment);
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        try {
            $updated = $this->adjustmentService->removeDraftItem($stockAdjustment, $line);

            if (!$updated) {
                return response()->json([
                    'success' => true,
                    'message' => 'تم حذف آخر صنف وإلغاء مسودة الجرد الفارغة.',
                    'data'    => null,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'تم حذف السطر من مسودة الجرد.',
                'data'    => new StockAdjustmentResource($updated),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * تقرير مراجعة المسودة قبل الاعتماد (الأصناف المتحركة أثناء الجرد + غير المجرودة ذات الرصيد)
     */
    public function review(Request $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $this->authorize('view', $stockAdjustment);
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        $review = $this->adjustmentService->getDraftReviewSummary($stockAdjustment);

        return response()->json([
            'success' => true,
            'data'    => [
                'adjustment'           => new StockAdjustmentResource($stockAdjustment),
                'summary'              => $review['summary'],
                'moved_items'          => $review['moved_items'],
                'uncounted_with_stock' => $review['uncounted_with_stock'],
            ],
        ]);
    }

    /**
     * اعتماد وترحيل مسودة التسوية الجردية وتوليد الحركات والقيد المالي الواحد
     */
    public function confirm(ConfirmStockAdjustmentRequest $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $this->authorize('confirm', $stockAdjustment);
        $this->assertUserCanAccessAdjustment($request, $stockAdjustment);

        try {
            $confirmed = $this->adjustmentService->confirmAdjustment(
                $stockAdjustment,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم اعتماد وترحيل مستند التسوية الجردية وتحديث المخزون وتوليد القيد بنجاح.',
                'data'    => new StockAdjustmentResource($confirmed),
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
                'message' => $e->getMessage(),
            ], 422);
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

    /**
     * تحديد مخزن جلسة الجرد السريع مع إلزام المستخدم المقيّد بمخزنه
     */
    private function resolveQuickCountStoreId(Request $request): int
    {
        $scopedStoreId = $request->user()?->scopedStoreId();
        if ($scopedStoreId) {
            $request->merge(['store_id' => $scopedStoreId]);
        }

        $validated = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
        ]);

        return (int) $validated['store_id'];
    }
}