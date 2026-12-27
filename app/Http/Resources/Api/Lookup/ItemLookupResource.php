<?php

namespace App\Http\Resources\Api\Lookup;

use App\Models\Setting;
use App\Models\Store;
use App\Services\Sales\SellingPriceResolver;
use App\Services\StoreUnitPolicyService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ItemLookupResource extends JsonResource
{
    /**
     * بيانات الصنف التشغيلية لعمليات البيع والبحث بدون تكلفة الشراء أو هوامش الربح أو بيانات الموردين
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentStoreId = $request->input('store_id');
        $minMargin = (float) $this->min_margin_percentage;

        // المستخدم المرتبط بفئة سعر يستلم سعره وحده دون بقية الفئات
        $pricedUser = $request->user()?->scopedPriceListId() ? $request->user() : null;
        $priceResolver = app(SellingPriceResolver::class);

        $currentStockRow = $this->stocks->where('store_id', $currentStoreId)->first();
        $currentStock = (float) ($currentStockRow?->current_quantity ?? 0);
        $usesBatchTracking = $this->usesBatchTracking();

        $sellableStock = $currentStock;
        $expiredStock = 0.0;
        $storeBatches = collect();

        if ($usesBatchTracking && $this->relationLoaded('batches')) {
            $warningDays = (int) Setting::get('inventory_expiry_warning_days', 90);
            $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
            $statusLabels = [
                'valid'         => 'صالح',
                'expiring_soon' => 'قريب الانتهاء',
                'expired'       => 'منتهي الصلاحية',
            ];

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

            $sanitizedBatches = $storeBatches->map(function ($batch) use ($warningDays, $blockExpired, $statusLabels) {
                $isExpired = $batch->isExpired();
                $expiryStatus = $batch->getExpiryStatus($warningDays);
                $currentQty = (float) $batch->current_quantity;

                return [
                    'id'                => $batch->id,
                    'item_id'           => $batch->item_id,
                    'store_id'          => $batch->store_id,
                    'batch_number'      => $batch->batch_number,
                    'expiry_date'       => $batch->expiry_date ? Carbon::parse($batch->expiry_date)->format('Y-m-d') : null,
                    'days_until_expiry' => $batch->daysUntilExpiry(),
                    'is_expired'        => $isExpired,
                    'expiry_status'     => $expiryStatus,
                    'expiry_status_lbl' => $statusLabels[$expiryStatus] ?? $expiryStatus,
                    'current_quantity'  => $currentQty,
                    'is_active'         => (bool) $batch->is_active,
                    'is_sellable'       => (bool) $batch->is_active
                        && $currentQty > 0.0001
                        && (!$blockExpired || !$isExpired),
                ];
            })->values();
        } else {
            $sanitizedBatches = collect();
        }

        $itemHasBarcode = $this->units->contains(fn ($itemUnit) => $itemUnit->barcodes->isNotEmpty());

        return [
            'id'                  => $this->id,
            'name'                => $this->name,
            'item_type'           => $this->item_type,
            'category_id'         => $this->category_id,
            'category_path'       => $this->category_path,
            'category_name'       => $this->category?->name,
            'base_unit_id'        => $this->base_unit_id,
            'base_unit_name'      => $this->baseUnit?->name,
            'is_active'           => (bool) $this->is_active,
            'is_composite'        => (bool) $this->is_composite,
            'track_batches'       => (bool) ($this->track_batches ?? true),
            'uses_batch_tracking' => $usesBatchTracking,
            'expiry_date'         => $this->expiry_date?->format('Y-m-d'),

            'current_stock'       => $currentStock,
            'sellable_stock'      => $sellableStock,
            'expired_stock'       => $expiredStock,

            ...$this->buildStoreDisplayFields($request, $currentStoreId, $currentStockRow?->relationLoaded('store') ? $currentStockRow->store : null, $currentStock, $sellableStock, $expiredStock),

            'batches'             => $this->when(
                $usesBatchTracking && $this->relationLoaded('batches'),
                fn () => $sanitizedBatches
            ),

            'components'          => $this->when($this->is_composite && $this->relationLoaded('components'), function () {
                return $this->components->map(function ($component) {
                    return [
                        'id'              => $component->id,
                        'child_item_id'   => $component->child_item_id,
                        'child_item_name' => $component->childItem?->name,
                        'quantity'        => (float) $component->quantity,
                    ];
                });
            }),

            'units'               => $this->units->map(function ($itemUnit) use ($minMargin, $pricedUser, $priceResolver, $itemHasBarcode) {
                $cost = (float) $itemUnit->cost;
                $minAllowedPrice = round($cost * (1 + ($minMargin / 100)), 2);

                return [
                    'id'                => $itemUnit->id,
                    'unit_id'           => $itemUnit->unit_id,
                    'unit_name'         => $itemUnit->unit?->name,
                    'conversion_factor' => (float) $itemUnit->conversion_factor,
                    'price'             => $pricedUser
                        ? $priceResolver->resolveForUser($itemUnit, $pricedUser)
                        : (float) $itemUnit->price,
                    'min_allowed_price' => $minAllowedPrice,

                    'barcodes'          => $itemUnit->barcodes->pluck('barcode'),
                    // على مستوى الصنف: تبقى صحيحة حتى لو استُبعدت الوحدة صاحبة الباركود في مخزن الجملة
                    'item_has_barcode'  => $itemHasBarcode,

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
     * حقول العرض الإضافية لعمليات البيع السريع والبحث المتكيفة مع وضع المخزن (جملة فقط أو عادي)
     *
     * @return array<string, mixed>
     */
    protected function buildStoreDisplayFields(
        Request $request,
        mixed $currentStoreId,
        ?Store $loadedStore,
        float $currentStock,
        float $sellableStock,
        float $expiredStock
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
            'display_is_fractional'  => $displayStock['is_fractional'],
            'display_label'          => $displayStock['label'],
        ];
    }
}
