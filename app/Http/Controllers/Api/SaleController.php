<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\Setting;
use App\Services\SaleService;
use App\Http\Requests\Sale\StoreSaleRequest;
use App\Http\Requests\Sale\UpdateSaleRequest;
use App\Http\Requests\Sale\SwapRawMaterialRequest;
use App\Http\Resources\Api\SaleResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Exception;

class SaleController extends Controller
{
    protected $saleService;

    /**
     * تفعيل الحماية البرمجية بناءً على الـ Policy وحقن محرك الخدمة اللوجستية للمبيعات
     */
    public function __construct(SaleService $saleService)
    {
        $this->saleService = $saleService;
        $this->authorizeResource(Sale::class, 'sale');
    }

    /**
     * استعراض قائمة فواتير المبيعات ومرتجع الكاشير مع تطبيق الفلاتر ونطاق التاريخ ديناميكياً
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->all();
        $user = $request->user();
        if ($user?->scopedCostCenterId()) {
            $filters['cost_center_id'] = $user->scopedCostCenterId();
        }
        if ($user?->scopedStoreId()) {
            $filters['store_id'] = $user->scopedStoreId();
        }

        // تمرير جميع معاملات التصفية المرسلة من الواجهة الأمامية مباشرة إلى محرك الخدمة
        $sales = $this->saleService->getPaginatedSales($filters, 15);

        return SaleResource::collection($sales);
    }

    /**
     * جلب ملخص مبيعات المستخدم الحالي لليوم مفصلاً بين الكاش والبنك والآجل والمرتجعات
     */
    public function dailySummary(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || ($user->cannot('create', Sale::class) && $user->cannot('viewAny', Sale::class))) {
            abort(403, 'عفواً، لا تملك صلاحية استعراض ملخص مبيعات اليوم.');
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);

        $summary = $this->saleService->getUserDailySummary(
            $user->id,
            $validated['date'] ?? null
        );

        return response()->json([
            'success' => true,
            'data'    => $summary,
        ]);
    }

    /**
     * حفظ فاتورة مبيعات كاشير أو مستند مرتجع جديد وتحديث المخازن والقيود فوراً
     */
    public function store(StoreSaleRequest $request): JsonResponse
    {
        try {
            $sale = $this->saleService->createSale(
                $request->validated(),
                $request->user()->id
            );

            // تأمين تحميل العلاقات الأساسية التي يتوقعها الـ Resource للعرض النظيف
            $sale->load(['store', 'costCenter', 'customer', 'salesRepresentative', 'collectionRepresentative', 'user', 'confirmer', 'treasury', 'bank']);

            $message = $sale->isDraft()
                ? 'تم حفظ مسودة فاتورة المبيعات بنجاح دون التأثير على المخازن أو الحسابات، بانتظار المراجعة والاعتماد.'
                : 'تم حفظ فاتورة المبيعات وتحديث حسابات العميل والصندوق والمخازن بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new SaleResource($sale)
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
                'message' => 'فشلت عملية حفظ الفاتورة: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * عرض تفاصيل فاتورة مبيعات معينة مع كافة سطورها وأصنافها المباعة وعلاقتها الشجرية مجهزة للطباعة
     */
    public function show(Request $request, Sale $sale): JsonResponse
    {
        $this->assertUserCanAccessSale($request, $sale);

        $relations = [
            'items.item',
            'items.itemUnit.unit',
            'store',
            'costCenter',
            'customer',
            'salesRepresentative',
            'collectionRepresentative',
            'parentInvoice',
            'journalEntry',
            'user',
            'confirmer',
            'treasury',
            'bank',
        ];

        if (Setting::get('inventory_enable_batches', false)) {
            $relations[] = 'items.batch';
            $relations[] = 'items.batchAllocations';
        }

        if (Setting::get('sales_enable_installments', false)) {
            $relations[] = 'installments';
        }

        $sale->load($relations);

        return response()->json([
            'success' => true,
            'data'    => new SaleResource($sale)
        ]);
    }

    /**
     * التعديل والتحديث الفوري لفاتورة المبيعات وعكس الأثر المالي والمخزني تلقائياً
     */
    public function update(UpdateSaleRequest $request, Sale $sale): JsonResponse
    {
        $this->assertUserCanAccessSale($request, $sale);

        try {
            $updatedSale = $this->saleService->updateSale($sale, $request->validated(), $request->user()->id);

            // إعادة ترطيب العلاقات الأساسية بعد التعديل لمنع الكراش في الـ Resource
            $updatedSale->load(['store', 'costCenter', 'customer', 'salesRepresentative', 'collectionRepresentative', 'user', 'confirmer', 'treasury', 'bank']);

            $message = $updatedSale->isDraft()
                ? 'تم تحديث مسودة فاتورة المبيعات بنجاح.'
                : 'تم تحديث فاتورة المبيعات وإعادة موازنة المستودعات والقيود المالية بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new SaleResource($updatedSale)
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
                'message' => 'فشلت عملية التحديث: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * الحذف الأرشيفي (Soft Delete) وعكس كافة حركات المخازن والحسابات المرتبطة بالفاتورة
     */
    public function destroy(Request $request, Sale $sale): JsonResponse
    {
        $this->assertUserCanAccessSale($request, $sale);

        try {
            $wasDraft = $sale->isDraft();
            $this->saleService->deleteSale($sale);

            return response()->json([
                'success' => true,
                'message' => $wasDraft
                    ? 'تم حذف مسودة فاتورة المبيعات بنجاح.'
                    : 'تم حذف مستند المبيعات وعكس أثره المالي واللوجستي من النظام بالكامل.'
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
                'message' => 'فشلت عملية الحذف: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * اعتماد وترحيل مسودة فاتورة مبيعات إلى فاتورة مؤكدة (خصم المخزون وتوليد القيد المحاسبي)
     */
    public function confirm(Request $request, Sale $sale): JsonResponse
    {
        $this->authorize('confirm', $sale);
        $this->assertUserCanAccessSale($request, $sale);

        try {
            $confirmedSale = $this->saleService->confirmSale($sale, $request->user()->id);

            $confirmedSale->load(['store', 'costCenter', 'customer', 'salesRepresentative', 'collectionRepresentative', 'user', 'confirmer', 'treasury', 'bank', 'items.item', 'items.itemUnit.unit']);

            return response()->json([
                'success' => true,
                'message' => 'تم اعتماد وترحيل فاتورة المبيعات وخصم المخزون وتوليد القيد المحاسبي بنجاح.',
                'data'    => new SaleResource($confirmedSale),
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
     * تبديل خامات الفاتورة بواسطة الفني وإعادة توازن المستودعات والـ Resource الموحد مع حفظ الحالة التشغيلية
     */
    public function swapRawMaterials(
        SwapRawMaterialRequest $request,
        Sale $sale
    ): JsonResponse {
        // 1. التحقق من صلاحية الفني عبر الـ Policy
        $this->authorize('swapRawMaterials', $sale);
        $this->assertUserCanAccessSale($request, $sale);

        // 2. تمرير المعاملات الثلاثة كاملة (الفاتورة، مصفوفة الأصناف، والحالة التشغيلية الجديدة)
        $updatedSale = $this->saleService->swapRawMaterials(
            $sale,
            $request->validated()['items'],
            $request->validated()['production_status']
        );

        // 3. شحن الفاتورة بالعلاقات الجردية والتحليلية المعتمدة قبل الترحيل للواجهة الأمامية
        $updatedSale->load(['store', 'costCenter', 'customer', 'salesRepresentative', 'collectionRepresentative', 'user', 'items.item', 'items.itemUnit.unit', 'treasury', 'bank']);

        // 4. إعادة الاستجابة الموحدة بنظام الحسابات المساعدة المتسق
        return response()->json([
            'success' => true,
            'message' => 'تم تبديل خامات الفاتورة وتحديث حالتها التشغيلية والأرصدة التكليفية والمخزنية بنجاح.',
            'data'    => new SaleResource($updatedSale)
        ]);
    }

    /**
     * منع موظف الفرع المربوط بمركز تكلفة أو مخزن من الوصول لفواتير فرع/مخزن آخر
     */
    private function assertUserCanAccessSale(Request $request, Sale $sale): void
    {
        $user = $request->user();
        $userCostCenterId = $user?->scopedCostCenterId();
        if ($userCostCenterId && (int) $sale->cost_center_id !== $userCostCenterId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى فواتير تابعة لمركز تكلفة آخر.');
        }

        $userStoreId = $user?->scopedStoreId();
        if ($userStoreId && (int) $sale->store_id !== $userStoreId) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى فواتير تابعة لمخزن آخر.');
        }
    }
}