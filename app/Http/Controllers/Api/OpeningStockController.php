<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OpeningStock;
use App\Models\Setting;
use App\Http\Requests\OpeningStock\OpeningStockRequest;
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

        $relations = ['store', 'user', 'journalEntry', 'items.item.units.unit', 'items.itemUnit.unit'];
        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
        }

        $effectiveStoreId = $request->user()?->scopedStoreId()
            ?? ($request->filled('store_id') ? $request->integer('store_id') : null);

        // شحن الأصناف ومصفوفة وحداتها الجديدة مسبقاً لحماية الخادم من استعلامات N+1
        $openingStocks = OpeningStock::with($relations)
            ->when($effectiveStoreId, fn ($q) => $q->where('store_id', $effectiveStoreId))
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
     * حفظ ومأسسة مستند بضاعة أول مدة جديد وتوليد قيده المالي فوراً عبر الخدمة
     */
    public function store(OpeningStockRequest $request): JsonResponse
    {
        $this->authorize('create', OpeningStock::class);

        try {
            $openingStock = $this->openingStockService->createOpeningStock(
                $request->validated(),
                Auth::id()
            );

            return (new OpeningStockResource($openingStock))
                ->additional([
                    'success' => true,
                    'message' => 'تم حفظ مستند بضاعة أول المدة، وحقن الكميات بالمخازن وتوليد القيد التأسيسي بنجاح.'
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

        $relations = ['items.item.units.unit', 'items.itemUnit.unit', 'store', 'user', 'journalEntry'];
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

        try {
            $updatedStock = $this->openingStockService->updateOpeningStock(
                $openingStock,
                $request->validated(),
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
     * منع المستخدم المقيّد بمخزن من الوصول لمستندات بضاعة أول المدة التابعة لمخزن آخر
     */
    private function assertUserCanAccessOpeningStock(Request $request, OpeningStock $openingStock): void
    {
        $scopedStoreId = $request->user()?->scopedStoreId();
        if ($scopedStoreId && (int) $openingStock->store_id !== $scopedStoreId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى مستند بضاعة أول مدة تابع لمخزن آخر.');
        }
    }
}