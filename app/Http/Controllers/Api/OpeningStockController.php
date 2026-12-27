<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OpeningStock;
use App\Models\Setting;
use App\Http\Requests\OpeningStock\OpeningStockRequest;
use App\Http\Requests\OpeningStock\UpsertOpeningStockDraftItemRequest;
use App\Http\Resources\Api\OpeningStockResource;
use App\Services\OpeningStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Exception;

class OpeningStockController extends Controller
{
    use AuthorizesRequests;

    protected OpeningStockService $openingStockService;

    public function __construct(OpeningStockService $openingStockService)
    {
        $this->openingStockService = $openingStockService;
    }

    /**
     * استعراض قائمة مستندات بضاعة أول المدة مع الـ Pagination والتحميل المسبق المطور للأداء
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', OpeningStock::class);

        $relations = ['store', 'user', 'confirmedBy', 'journalEntry', 'items.item.units.unit', 'items.itemUnit.unit'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? $request->integer('store_id') : null);

        // شحن الأصناف ومصفوفة وحداتها الجديدة مسبقاً لحماية الخادم من استعلامات N+1
        $openingStocks = OpeningStock::with($relations)
            ->when($effectiveStoreId, fn ($q) => $q->where('store_id', $effectiveStoreId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim((string) $request->input('search'));
                $q->where(function ($sub) use ($search) {
                    $sub->where('opening_number', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%");
                });
            })
            ->latest('opening_date')
            ->latest('id')
            ->paginate((int) $request->get('per_page', 15));

        return OpeningStockResource::collection($openingStocks)->response();
    }

    /**
     * حفظ ومأسسة مستند بضاعة أول مدة جديد (مسودة أو مؤكد وتوليد قيده المالي فوراً عبر الخدمة)
     */
    public function store(OpeningStockRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $isDraft = ($validated['status'] ?? OpeningStock::STATUS_CONFIRMED) === OpeningStock::STATUS_DRAFT;

        $this->authorize($isDraft ? 'createDraft' : 'createConfirmed', OpeningStock::class);

        try {
            $openingStock = $this->openingStockService->createOpeningStock(
                $validated,
                Auth::id()
            );

            $message = $isDraft
                ? 'تم حفظ مسودة بضاعة أول المدة بنجاح دون التأثير على المخزون أو القيود.'
                : 'تم حفظ مستند بضاعة أول المدة، وحقن الكميات بالمخازن وتوليد القيد التأسيسي بنجاح.';

            return (new OpeningStockResource($openingStock))
                ->additional([
                    'success' => true,
                    'message' => $message,
                ])
                ->response()
                ->setStatusCode(201);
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
     * عرض تفاصيل مستند بضاعة أول مدة مفرد مع سطور الأصناف وعلاقة العبور الجديدة
     */
    public function show(Request $request, OpeningStock $openingStock): JsonResponse
    {
        $this->authorize('view', $openingStock);
        $this->assertUserCanAccessOpeningStock($request, $openingStock);

        $relations = ['items.item.units.unit', 'items.item.stocks', 'items.itemUnit.unit', 'store', 'user', 'confirmedBy', 'journalEntry'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $openingStock->load($relations);

        return (new OpeningStockResource($openingStock))
            ->additional(['success' => true])
            ->response();
    }

    /**
     * تعديل مستند قائمة وعكس الحركات المخزنية والمالية السابقة بأمان لقفل الفترة
     */
    public function update(OpeningStockRequest $request, OpeningStock $openingStock): JsonResponse
    {
        $this->authorize('update', $openingStock);
        $this->assertUserCanAccessOpeningStock($request, $openingStock);

        $validated = $request->validated();
        if ($openingStock->isDraft() && ($validated['status'] ?? null) === OpeningStock::STATUS_CONFIRMED) {
            $this->authorize('confirm', $openingStock);
        }

        try {
            $updatedStock = $this->openingStockService->updateOpeningStock(
                $openingStock,
                $validated,
                Auth::id()
            );

            return (new OpeningStockResource($updatedStock))
                ->additional([
                    'success' => true,
                    'message' => 'تم تحديث مستند بضاعة أول المدة وإعادة احتساب الأثر المخزني والمالي بنجاح.'
                ])
                ->response();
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
     * حذف مستند تسوية أول المدة ناعماً وإزاحة أثره بالكامل ميكانيكياً عبر الخدمة المختصة
     */
    public function destroy(Request $request, OpeningStock $openingStock): JsonResponse
    {
        $this->authorize('delete', $openingStock);
        $this->assertUserCanAccessOpeningStock($request, $openingStock);

        try {
            $this->openingStockService->deleteOpeningStock($openingStock);

            return response()->json([
                'success' => true,
                'message' => 'تم حذف مستند بضاعة أول المدة ناعماً وعكس كامل أثره المالي واللوجستي من الدفاتر والمخازن.'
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
     * جلب مسودة بضاعة أول المدة المفتوحة للمخزن أو إنشاء واحدة جديدة لجلسة الجرد السريع
     */
    public function activeDraft(Request $request): JsonResponse
    {
        $this->authorize('createDraft', OpeningStock::class);

        $draft = $this->openingStockService->getOrCreateActiveDraft(
            $this->resolveQuickCountStoreId($request),
            (int) $request->user()->id
        );

        return (new OpeningStockResource($draft))
            ->additional(['success' => true])
            ->response()
            ->setStatusCode(200);
    }

    /**
     * قراءة مسودة أول المدة الجارية للمخزن دون إنشاء أي مستند (data = null عند عدم وجود جرد جارٍ)
     */
    public function currentDraft(Request $request): JsonResponse
    {
        $this->authorize('createDraft', OpeningStock::class);

        $draft = $this->openingStockService->findActiveDraft($this->resolveQuickCountStoreId($request));

        return response()->json([
            'success' => true,
            'data'    => $draft ? new OpeningStockResource($draft) : null,
        ]);
    }

    /**
     * حفظ صنف في مسودة أول المدة الجارية للمخزن، وفتح المسودة تلقائياً مع أول صنف
     */
    public function saveItemToActiveDraft(UpsertOpeningStockDraftItemRequest $request): JsonResponse
    {
        // نفس صلاحية حفظ بقية الأصناف في المسودة حتى لا يتوقف المستخدم بعد أول صنف
        $this->authorize('update', new OpeningStock(['status' => OpeningStock::STATUS_DRAFT]));

        $storeId = $this->resolveQuickCountStoreId($request);

        try {
            $result = $this->openingStockService->saveItemToActiveDraft(
                $storeId,
                $request->validated(),
                (int) $request->user()->id
            );

            return (new OpeningStockResource($result['opening_stock']))
                ->additional([
                    'success'  => true,
                    'message'  => 'تم حفظ الصنف في مسودة بضاعة أول المدة بنجاح.',
                    'warnings' => $result['warnings'],
                ])
                ->response()
                ->setStatusCode(200);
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
     * حفظ أو تحديث أو جمع صنف واحد داخل مسودة بضاعة أول المدة لحظياً
     */
    public function upsertDraftItem(UpsertOpeningStockDraftItemRequest $request, OpeningStock $openingStock): JsonResponse
    {
        $this->authorize('update', $openingStock);
        $this->assertUserCanAccessOpeningStock($request, $openingStock);

        try {
            $result = $this->openingStockService->upsertDraftItem(
                $openingStock,
                $request->validated(),
                (int) $request->user()->id
            );

            return (new OpeningStockResource($result['opening_stock']))
                ->additional([
                    'success'  => true,
                    'message'  => 'تم حفظ الصنف في مسودة بضاعة أول المدة بنجاح.',
                    'warnings' => $result['warnings'],
                ])
                ->response();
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
     * حذف سطر صنف محدد من مسودة بضاعة أول المدة
     */
    public function removeDraftItem(Request $request, OpeningStock $openingStock, int $line): JsonResponse
    {
        $this->authorize('update', $openingStock);
        $this->assertUserCanAccessOpeningStock($request, $openingStock);

        try {
            $updated = $this->openingStockService->removeDraftItem($openingStock, $line);

            if (!$updated) {
                return response()->json([
                    'success' => true,
                    'message' => 'تم حذف آخر صنف وإلغاء مسودة بضاعة أول المدة الفارغة.',
                    'data'    => null,
                ]);
            }

            return (new OpeningStockResource($updated))
                ->additional([
                    'success' => true,
                    'message' => 'تم حذف السطر من مسودة بضاعة أول المدة.',
                ])
                ->response();
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * اعتماد وترحيل مسودة بضاعة أول المدة وتوليد الحركات والقيد المالي الواحد
     */
    public function confirm(Request $request, OpeningStock $openingStock): JsonResponse
    {
        $this->authorize('confirm', $openingStock);
        $this->assertUserCanAccessOpeningStock($request, $openingStock);

        $options = $request->validate([
            'opening_date' => ['nullable', 'date'],
            'notes'        => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $confirmed = $this->openingStockService->confirmOpeningStock(
                $openingStock,
                (int) $request->user()->id,
                $options
            );

            return (new OpeningStockResource($confirmed))
                ->additional([
                    'success' => true,
                    'message' => 'تم اعتماد وترحيل مستند بضاعة أول المدة وتوليد القيد التأسيسي بنجاح.',
                ])
                ->response();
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
     * منع المستخدم المقيّد بمخزن من الوصول لمستندات بضاعة أول المدة التابعة لمخزن آخر
     */
    private function assertUserCanAccessOpeningStock(Request $request, OpeningStock $openingStock): void
    {
        $scopedStoreId = $request->user()?->scopedStoreId();
        if ($scopedStoreId && (int) $openingStock->store_id !== $scopedStoreId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى مستند بضاعة أول مدة تابع لمخزن آخر.');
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