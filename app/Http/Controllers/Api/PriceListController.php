<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PriceList\SavePriceListRequest;
use App\Http\Resources\Api\PriceListResource;
use App\Models\PriceList;
use Illuminate\Http\JsonResponse;

class PriceListController extends Controller
{
    /**
     * جلب قائمة فئات الأسعار المعتمدة لتغذية الـ Store والمصفوفة في الفرونت إند
     */
    public function index(): JsonResponse
    {
        // جلب الفئات الافتراضية المرتبة تصاعدياً (الحذف الناعم يتم معالجته تلقائياً عبر الموديل)
        $priceLists = PriceList::orderBy('id', 'asc')->get();

        return response()->json([
            'success' => true,
            'data'    => PriceListResource::collection($priceLists)
        ]);
    }

    /**
     * إضافة فئة سعر جديدة
     */
    public function store(SavePriceListRequest $request): JsonResponse
    {
        $this->authorize('create', PriceList::class);

        $priceList = PriceList::create($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'تم إضافة فئة السعر بنجاح.',
            'data'    => new PriceListResource($priceList),
        ], 201);
    }

    /**
     * تعديل اسم فئة سعر قائمة
     */
    public function update(SavePriceListRequest $request, PriceList $priceList): JsonResponse
    {
        $this->authorize('update', $priceList);

        $priceList->update($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'تم تعديل فئة السعر بنجاح.',
            'data'    => new PriceListResource($priceList),
        ]);
    }

    /**
     * حذف فئة سعر غير مستخدمة (الفئة المستخدمة يُعدَّل اسمها ولا تُحذف حتى لا تتغير أسعار البيع)
     */
    public function destroy(PriceList $priceList): JsonResponse
    {
        $this->authorize('delete', $priceList);

        $reason = match (true) {
            $priceList->users()->exists()     => 'مرتبطة بمستخدمين',
            $priceList->customers()->exists() => 'مرتبطة بعملاء',
            $priceList->unitPrices()->where('price', '>', 0)->whereHas('item')->exists() => 'مسجلة لها أسعار في الأصناف',
            default => null,
        };

        if ($reason) {
            return response()->json([
                'success' => false,
                'message' => "لا يمكن حذف فئة السعر ({$priceList->name}) لأنها {$reason}. يمكنك تعديل اسمها بدلاً من حذفها.",
            ], 422);
        }

        $priceList->delete();

        return response()->json([
            'success' => true,
            'message' => 'تم حذف فئة السعر بنجاح.',
        ]);
    }
}
