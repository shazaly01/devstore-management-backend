<?php

namespace App\Http\Resources\Api;

use App\Models\Setting;
use App\Models\Store;
use App\Services\Sales\SellingPriceResolver;
use App\Services\StoreUnitPolicyService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // التقاط معرف المخزن الحالي المرسل من فلاتر الواجهة الأمامية
        $currentStoreId = $request->input('store_id');
        $minMargin = (float) $this->min_margin_percentage;

        // المستخدم المرتبط بفئة سعر يستلم سعره وحده، إلا من يعمل على شاشات تحفظ أسعار الأصناف
        $user = $request->user();
        $pricedUser = $user?->scopedPriceListId() && !$user->managesItemPrices() ? $user : null;
        $priceResolver = app(SellingPriceResolver::class);

        $currentStockRow = $this->stocks->where('store_id', $currentStoreId)->first();
        $currentStock = (float) ($currentStockRow?->current_quantity ?? 0);
        $reorderLevel = (float) ($currentStockRow?->reorder_level ?? 0);
        $usesBatchTracking = $this->usesBatchTracking();

        $sellableStock = $currentStock;
        $expiredStock = 0.0;
        $storeBatches = collect();

        if ($usesBatchTracking && $this->relationLoaded('batches')) {
            $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);

            $storeBatches = $this->batches
                ->when($currentStoreId, fn ($collection) => $collection->where('store_id', (int) $currentStoreId))
                ->sortBy([
                    ['expiry_date', 'asc'],
                    ['id', 'asc'],
                ])
                ->values();

            $expiredStock = round((float) $storeBatches
                ->filter(fn ($batch) => $batch->isExpired())
                ->sum('current_quantity'), 4);

            $sellableStock = round((float) $storeBatches
                ->filter(function ($batch) use ($blockExpired) {
                    if (!$batch->is_active || (float) $batch->current_quantity <= 0.0001) {
                        return false;
                    }

                    return !$blockExpired || !$batch->isExpired();
                })
                ->sum('current_quantity'), 4);
        }

        return [
            'id'                     => $this->id,
            'name'                   => $this->name,
            'item_type'              => $this->item_type,
            'profit_margin'          => (float) $this->profit_margin,
            'purchase_currency_id'   => $this->purchase_currency_id,
            'purchase_currency_name' => $this->purchaseCurrency?->name,
            'purchase_currency_code' => $this->purchaseCurrency?->code,
            'pricing_policy'         => $this->pricing_policy ?? 'manual',
            'min_margin_percentage'  => $minMargin,
            'rounding_rule'          => $this->rounding_rule ?? 'none',
            'category_id'            => $this->category_id,
            'category_path'          => $this->category_path,
            'category_name'          => $this->category?->name,
            'base_unit_id'           => $this->base_unit_id,
            'base_unit_name'         => $this->baseUnit?->name,
            'is_active'              => (bool) $this->is_active,
            'is_composite'           => (bool) $this->is_composite,
            'track_batches'          => (bool) ($this->track_batches ?? true),
            'uses_batch_tracking'    => $usesBatchTracking,
            'expiry_date'            => $this->expiry_date?->format('Y-m-d'),
            'created_at'             => $this->created_at?->format('Y-m-d H:i:s'),

            // حقن المخزون اللحظي الفعلي بناءً على المخزن المحدد في طلب الفلترة الحالي
            'current_stock'          => $currentStock,
            'sellable_stock'         => $sellableStock,
            'expired_stock'          => $expiredStock,

            // حقن حد الطلب الفعلي المخصص لهذا المخزن بالتحديد لإطلاقه في شاشات التنبيه
            'reorder_level'          => $reorderLevel,

            ...$this->buildStoreDisplayFields($request, $currentStoreId, $currentStockRow?->relationLoaded('store') ? $currentStockRow->store : null, $currentStock, $sellableStock, $expiredStock, $reorderLevel),

            // قائمة التشغيلات المتاحة في المخزن الحالي مرتبة حسب FEFO عند تحميلها مسبقاً
            'batches'                => $this->when(
                $usesBatchTracking && $this->relationLoaded('batches'),
                fn () => ItemBatchResource::collection($storeBatches)
            ),

            // شحن قائمة المكونات التفصيلية فقط إذا كان الصنف تجميعياً والعلاقة محملة مسبقاً لتفادي الـ N+1
            'components'             => $this->when($this->is_composite && $this->relationLoaded('components'), function () {
                return $this->components->map(function ($component) {
                    return [
                        'id'              => $component->id,
                        'child_item_id'   => $component->child_item_id,
                        'child_item_name' => $component->childItem?->name,
                        'quantity'        => (float) $component->quantity,
                    ];
                });
            }),

            // تجميع الهيكل الشجري اللانهائي والمصفوفة السعرية بالكامل للفرونت إند
            'units'                  => $this->units->map(function ($itemUnit) use ($minMargin, $pricedUser, $priceResolver) {
                $cost = (float) $itemUnit->cost;
                $minAllowedPrice = round($cost * (1 + ($minMargin / 100)), 2);

                return [
                    'id'                => $itemUnit->id,
                    'unit_id'           => $itemUnit->unit_id,
                    'unit_name'         => $itemUnit->unit?->name,
                    'conversion_factor' => (float) $itemUnit->conversion_factor,
                    'cost'              => $cost,
                    'foreign_cost'      => $itemUnit->foreign_cost !== null ? (float) $itemUnit->foreign_cost : null,
                    'price'             => $pricedUser
                        ? $priceResolver->resolveForUser($itemUnit, $pricedUser)
                        : (float) $itemUnit->price,
                    'min_allowed_price' => $minAllowedPrice,
                    ...(array_key_exists('is_used', $itemUnit->getAttributes()) ? ['is_used' => (bool) $itemUnit->is_used] : []),

                    // الباركودات اللانهائية التابعة لهذه الوحدة بالتحديد
                    'barcodes'          => $itemUnit->barcodes->pluck('barcode'),

                    // مصفوفة الأسعار والخصومات التابعة لهذه الوحدة (Pricing Matrix)
                    'prices'            => $pricedUser ? [] : $itemUnit->prices->map(function ($unitPrice) {
                        return [
                            'id'                  => $unitPrice->id,
                            'price_list_id'       => $unitPrice->price_list_id,
                            'price_list_name'     => $unitPrice->priceList?->name,
                            'discount_percentage' => (float) $unitPrice->discount_percentage,
                            'price'               => (float) $unitPrice->price,
                        ];
                    }),
                ];
            }),
        ];
    }

    /**
     * حقول العرض الإضافية المتكيفة مع وضع المخزن (جملة فقط أو عادي) مع الحفاظ الكامل على المفاتيح القائمة
     *
     * @return array<string, mixed>
     */
    protected function buildStoreDisplayFields(
        Request $request,
        mixed $currentStoreId,
        ?Store $loadedStore,
        float $currentStock,
        float $sellableStock,
        float $expiredStock,
        float $reorderLevel
    ): array {
        $store = $loadedStore;
        if (!$store && $currentStoreId) {
            $cacheKey = '_wholesale_store_' . (int) $currentStoreId;
            if ($request->attributes->has($cacheKey)) {
                $store = $request->attributes->get($cacheKey);
            } else {
                $store = Store::find((int) $currentStoreId);
                $request->attributes->set($cacheKey, $store);
            }
        }

        $policy = app(StoreUnitPolicyService::class);
        $displayStock = $policy->formatQuantityForStore($store, $this->resource, $currentStock);
        $displaySellable = $policy->formatQuantityForStore($store, $this->resource, $sellableStock);
        $displayExpired = $policy->formatQuantityForStore($store, $this->resource, $expiredStock);
        $displayReorder = $policy->formatQuantityForStore($store, $this->resource, $reorderLevel);

        return [
            'store_wholesale_only'   => (bool) ($store?->wholesale_only ?? false),
            'store_default_to_largest_unit' => (bool) ($store?->default_to_largest_unit ?? false),
            'display_item_unit_id'   => $displayStock['item_unit_id'],
            'display_unit_id'        => $displayStock['unit_id'],
            'display_unit_name'      => $displayStock['unit_name'],
            'display_factor'         => $displayStock['factor'],
            'display_stock'          => $displayStock['quantity'],
            'display_sellable_stock' => $displaySellable['quantity'],
            'display_expired_stock'  => $displayExpired['quantity'],
            'display_reorder_level'  => $displayReorder['quantity'],
            'display_is_fractional'  => $displayStock['is_fractional'],
            'display_label'          => $displayStock['label'],
        ];
    }
}