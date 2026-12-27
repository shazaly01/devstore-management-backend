<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Item\StoreItemRequest;
use App\Http\Requests\Item\UpdateItemPricesRequest;
use App\Http\Requests\Item\UpdateItemRequest; // [تعديل التوافق]: استيراد ريكويست التحديث المطور
use App\Http\Resources\Api\ItemResource;
use App\Models\Item;
use App\Models\Setting;
use App\Services\ItemService;
use App\Services\Pricing\QuickItemPricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Http\Requests\Item\RefreshStockRequest;
use Illuminate\Http\JsonResponse;

class ItemController extends Controller
{
    protected ItemService $itemService;

    /**
     * حقن طبقة الخدمة الحركية داخل الـ Controller
     */
    public function __construct(ItemService $itemService)
    {
        $this->itemService = $itemService;
    }

    /**
     * جلب قائمة الأصناف بناءً على محركات الفلترة والبحث المتقدم مدمجاً بها المخزون اللحظي
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Item::class);

        // التحقق من وجود المخزن في شاشات العمليات (مبيعات/مشتريات) لضمان دقة القراءة
        $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id']
        ], [
            'store_id.required' => 'عفواً، يجب تحديد المخزن أولاً قبل البدء بالبحث عن الأصناف.'
        ]);

        $filters = $request->only([
            'search',
            'item_type',
            'category_id',
            'is_active',
            'all',
            'stockable_only',
            'uncounted_only',
            'draft_type',
            'draft_id',
        ]);
        $filters['for_sale'] = $request->boolean('for_sale');
        $filters['include_zero_batches'] = $request->boolean('include_zero_batches');

        // تفعيل فلترة الأصناف المتوفرة فقط حصراً في شاشة البيع عند تفعيل ضبط المخزون لحساب المستخدم
        if ($request->boolean('for_sale') && (bool) $request->user()?->stock_control) {
            $filters['only_in_stock'] = true;
        }

        // استدعاء محرك البحث المطور من طبقة الخدمة وحقن المخزون اللحظي مباشرة
        $items = $this->itemService->searchWithStock($filters, (int) $request->store_id);

        return ItemResource::collection($items);
    }

    /**
     * تسجيل صنف جديد في النظام وتفويض العملية بالكامل للـ Service
     */
    public function store(StoreItemRequest $request): JsonResponse
    {
        $this->authorize('create', Item::class);

        $item = $this->itemService->create($request->validated());

        return response()->json([
            'status'  => true,
            'message' => 'تم تسجيل الصنف الجديد ومصفوفة أسعاره بنجاح في النظام.',
            'data'    => new ItemResource($item)
        ], 201);
    }

    /**
     * عرض تفاصيل الصنف بالكامل شجرياً مع مصفوفات الوحدات والباركودات والمكونات التجميعية والتشغيلات
     */
    public function show(Request $request, Item $item): ItemResource
    {
        $this->authorize('view', $item);

        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;

        $relations = [
            'units.unit',
            'units.barcodes',
            'units.prices.priceList',
            'baseUnit',
            'category',
            'purchaseCurrency',
            'components.childItem',
            'stocks' => function ($q) use ($storeId) {
                if ($storeId) {
                    $q->where('store_id', $storeId);
                }
            },
        ];

        if (Setting::get('inventory_enable_batches', false)) {
            $relations['batches'] = function ($q) use ($storeId) {
                if ($storeId) {
                    $q->where('store_id', $storeId);
                }
                $q->where('current_quantity', '>', 0.0001)
                  ->orderBy('expiry_date', 'asc')
                  ->orderBy('id', 'asc');
            };
        }

        $item->load($relations);

        // نافذة التسعير تحتاج معرفة الوحدات المستخدمة في مستندات لأن معاملها لا يتغير
        if ($request->boolean('with_unit_usage')) {
            $usedUnitIds = app(QuickItemPricingService::class)->usedUnitIds($item->units->modelKeys());
            $item->units->each(fn ($unit) => $unit->setAttribute('is_used', in_array($unit->id, $usedUnitIds, true)));
        }

        return new ItemResource($item);
    }

    /**
     * تحديث ومزامنة بيانات الصنف ومصفوفاته اللانهائية
     */
    public function update(UpdateItemRequest $request, string $id): JsonResponse
    {
        $item = Item::findOrFail($id);
        $this->authorize('update', $item);

        // [تعديل التوافق]: تمرير ريكويست التحديث المعتمد لضمان تخطي فحص باركودات الصنف نفسه
        $updatedItem = $this->itemService->update((int)$id, $request->validated());

        return response()->json([
            'status'  => true,
            'message' => 'تم تحديث بيانات الصنف ومزامنة مصفوفة أسعاره بنجاح.',
            'data'    => new ItemResource($updatedItem)
        ], 200);
    }

    /**
     * التعديل السريع لأسعار الصنف وتكلفته ومعاملات وحداته من قائمة الأصناف
     */
    public function updatePrices(UpdateItemPricesRequest $request, Item $item, QuickItemPricingService $pricingService): JsonResponse
    {
        $this->authorize('update', $item);

        $data = $request->validated();
        $updatedItem = $pricingService->update(
            $item,
            $data['prices'] ?? [],
            $request->user()->id,
            $data['units'] ?? [],
            isset($data['profit_margin']) ? (float) $data['profit_margin'] : null
        );

        return response()->json([
            'status'  => true,
            'message' => 'تم تحديث أسعار الصنف بنجاح.',
            'data'    => new ItemResource($updatedItem)
        ]);
    }

    /**
     * حذف الصنف وحذف مصفوفاته بشكل أرشيفي ناعم (Soft Delete)
     */
    public function destroy(string $id): JsonResponse
    {
        $item = Item::findOrFail($id);
        $this->authorize('delete', $item);

        $this->itemService->delete((int)$id);

        return response()->json([
            'status'  => true,
            'message' => 'تم استبعاد وحذف الصنف بنجاح من قاعدة البيانات النشطة.'
        ], 200);
    }

    /**
     * تحديث فوري عالي الأداء لكميات الأصناف المفتوحة بالشبكة عند تغيير المخزن
     */
    public function refreshStock(RefreshStockRequest $request): AnonymousResourceCollection
    {
        // التحقق من صلاحية العرض العام للأصناف مركزياً
        $this->authorize('viewAny', Item::class);

        $updatedStocks = $this->itemService->refreshStockLevels(
            (int) $request->validated()['store_id'],
            $request->validated()['item_ids']
        );

        // إعادة مصفوفة خفيفة وموحدة الهيكلية عبر نفس الـ Resource
        return ItemResource::collection($updatedStocks);
    }

    /**
     * تحديث حد الطلب للصنف داخل مخزن محدد وتفويض العملية لطبقة الخدمة
     */
    public function updateReorderLevel(\App\Http\Requests\Item\UpdateItemReorderLevelRequest $request, string $id): JsonResponse
    {
        // 1. جلب الصنف والتحقق من صلاحية التعديل عبر الـ Policy المعتمدة بنظامك
        $item = Item::findOrFail($id);
        $this->authorize('update', $item);

        // 2. استدعاء محرك الحفظ والتحديث الذكي من طبقة الخدمة
        $this->itemService->updateReorderLevel(
            (int) $id,
            (int) $request->validated()['store_id'],
            (float) $request->validated()['reorder_level']
        );

        // 3. إرجاع استجابة موحدة متوافقة مع معايير مشروعك
        return response()->json([
            'status'  => true,
            'message' => 'تم تحديث حد الطلب للصنف بالمخزن المحدد بنجاح.'
        ], 200);
    }
}