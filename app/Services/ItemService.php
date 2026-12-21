<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\ItemBarcode;
use App\Models\ItemUnitPrice;
use App\Models\ItemComponent;
use App\Models\Setting;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ItemService
{
    /**
     * إنشاء صنف جديد مع كافة مصفوفات الوحدات والأسعار وسياسات التسعير والباركودات والمكونات التجميعية
     */
    public function create(array $data): Item
    {
        return DB::transaction(function () use ($data) {
            // 1. تسجيل البيانات الأساسية الثابتة للصنف بما فيها سياسات التسعير وعلم التجميع وتتبع التشغيلات وتاريخ الصلاحية
            $item = Item::create([
                'name'                  => $data['name'],
                'item_type'             => $data['item_type'],
                'profit_margin'         => $data['profit_margin'] ?? 0,
                'purchase_currency_id'  => $data['purchase_currency_id'] ?? null,
                'pricing_policy'        => $data['pricing_policy'] ?? 'manual',
                'min_margin_percentage' => $data['min_margin_percentage'] ?? 0,
                'rounding_rule'         => $data['rounding_rule'] ?? 'none',
                'category_id'           => $data['category_id'] ?? null,
                'category_path'         => $data['category_path'] ?? null,
                'base_unit_id'          => $data['base_unit_id'],
                'is_active'             => $data['is_active'] ?? true,
                'is_composite'          => $data['is_composite'] ?? false,
                'track_batches'         => $data['track_batches'] ?? true,
                'expiry_date'           => $data['expiry_date'] ?? null,
            ]);

            // 2. تدوين مصفوفة المكونات والمواد الخام إذا كان الصنف تجميعياً
            if ($item->is_composite && !empty($data['components'])) {
                foreach ($data['components'] as $componentData) {
                    ItemComponent::create([
                        'parent_item_id' => $item->id,
                        'child_item_id'  => $componentData['child_item_id'],
                        'quantity'       => $componentData['quantity'],
                    ]);
                }
            }

            // 3. تدوين مصفوفة الوحدات المرسلة عبر الـ Request
            foreach ($data['units'] as $unitData) {
                $itemUnit = ItemUnit::create([
                    'item_id'           => $item->id,
                    'unit_id'           => $unitData['unit_id'],
                    'conversion_factor' => $unitData['conversion_factor'],
                    'cost'              => $unitData['cost'],
                    'foreign_cost'      => $unitData['foreign_cost'] ?? null,
                    'price'             => $unitData['price'],
                ]);

                // 4. ربط وتدوين الباركودات المتعددة التابعة لهذه الوحدة
                if (!empty($unitData['barcodes'])) {
                    foreach ($unitData['barcodes'] as $barcode) {
                        ItemBarcode::create([
                            'item_id'      => $item->id,
                            'item_unit_id' => $itemUnit->id,
                            'barcode'      => $barcode,
                        ]);
                    }
                }

                // 5. بناء خلايا مصفوفة أسعار البيع وفئات الخصم لهذه الوحدة
                if (!empty($unitData['prices'])) {
                    foreach ($unitData['prices'] as $priceData) {
                        ItemUnitPrice::create([
                            'item_id'             => $item->id,
                            'item_unit_id'        => $itemUnit->id,
                            'price_list_id'       => $priceData['price_list_id'],
                            'discount_percentage' => $priceData['discount_percentage'] ?? 0,
                            'price'               => $priceData['price'],
                        ]);
                    }
                }
            }

            return $item->load(['units.unit', 'units.barcodes', 'units.prices.priceList', 'baseUnit', 'category', 'components.childItem', 'purchaseCurrency']);
        });
    }

    /**
     * تحديث بيانات الصنف ومزامنة مصفوفاته وسياسات التسعير بأمان كامل ومعالجة المكونات التجميعية بدقة
     */
    public function update(int $id, array $data): Item
    {
        return DB::transaction(function () use ($id, $data) {
            $item = Item::findOrFail($id);

            $trackBatches = array_key_exists('track_batches', $data)
                ? (bool) $data['track_batches']
                : (bool) ($item->track_batches ?? true);

            $oldTrackBatches = (bool) ($item->track_batches ?? true);
            $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);

            // منع تبديل خيار تتبع التشغيلات لصنف يمتلك أرصدة قائمة لحماية تطابق item_stocks مع item_batches
            if ($trackBatches !== $oldTrackBatches && $batchesEnabled) {
                $hasStockBalance = ItemStock::where('item_id', $item->id)
                    ->whereRaw('ABS(current_quantity) > 0.0001')
                    ->exists();

                $hasBatchBalance = ItemBatch::where('item_id', $item->id)
                    ->whereRaw('ABS(current_quantity) > 0.0001')
                    ->exists();

                if ($hasStockBalance || $hasBatchBalance) {
                    throw ValidationException::withMessages([
                        'track_batches' => [
                            'لا يمكن تغيير خيار تتبع التشغيلات لصنف يمتلك أرصدة مخزنية قائمة؛ يرجى تصفير رصيد الصنف عبر التسوية الجردية أولاً.'
                        ],
                    ]);
                }
            }

            $willUseBatchTracking = $batchesEnabled
                && $trackBatches
                && ($data['item_type'] ?? $item->item_type) !== 'service'
                && !((bool) ($data['is_composite'] ?? false));

            // 1. تحديث البيانات الإدارية وسياسات التسعير الثابتة للصنف
            $updatePayload = [
                'name'                  => $data['name'],
                'item_type'             => $data['item_type'],
                'profit_margin'         => $data['profit_margin'] ?? 0,
                'purchase_currency_id'  => $data['purchase_currency_id'] ?? null,
                'pricing_policy'        => $data['pricing_policy'] ?? 'manual',
                'min_margin_percentage' => $data['min_margin_percentage'] ?? 0,
                'rounding_rule'         => $data['rounding_rule'] ?? 'none',
                'category_id'           => $data['category_id'] ?? null,
                'category_path'         => $data['category_path'] ?? null,
                'base_unit_id'          => $data['base_unit_id'],
                'is_active'             => $data['is_active'] ?? true,
                'is_composite'          => $data['is_composite'],
                'track_batches'         => $trackBatches,
            ];

            // حماية expiry_date المحسوب تلقائياً من التشغيلات من المسح عند تعديل بطاقة الصنف
            if (!$willUseBatchTracking) {
                $updatePayload['expiry_date'] = $data['expiry_date'] ?? null;
            }

            $item->update($updatePayload);

            // 2. المزامنة الذكية للمكونات التجميعية: مسح القديم وإعادة البناء
            ItemComponent::where('parent_item_id', $item->id)->forceDelete();
            if ($item->is_composite && !empty($data['components'])) {
                foreach ($data['components'] as $componentData) {
                    ItemComponent::create([
                        'parent_item_id' => $item->id,
                        'child_item_id'  => $componentData['child_item_id'],
                        'quantity'       => $componentData['quantity'],
                    ]);
                }
            }

            // 3. استخراج مصفوفة معرفات الوحدات القادمة من الـ Request للمقارنة
            $incomingUnitIds = collect($data['units'])->pluck('unit_id')->toArray();

            // 4. التعامل مع الوحدات التي تم حذفها من الواجهة: تحويلها لحذف ناعم (Soft Delete)
            $unitsToRemove = ItemUnit::where('item_id', $item->id)
                ->whereNotIn('unit_id', $incomingUnitIds)
                ->get();

            foreach ($unitsToRemove as $oldUnit) {
                ItemBarcode::where('item_unit_id', $oldUnit->id)->forceDelete();
                ItemUnitPrice::where('item_unit_id', $oldUnit->id)->forceDelete();
                $oldUnit->delete();
            }

            // 5. المزامنة الذكية للوحدات المتبقية أو المعاد إحيائها
            foreach ($data['units'] as $unitData) {
                $itemUnit = ItemUnit::withTrashed()->updateOrCreate(
                    [
                        'item_id' => $item->id,
                        'unit_id' => $unitData['unit_id']
                    ],
                    [
                        'conversion_factor' => $unitData['conversion_factor'],
                        'cost'              => $unitData['cost'],
                        'foreign_cost'      => $unitData['foreign_cost'] ?? null,
                        'price'             => $unitData['price'],
                        'deleted_at'        => null
                    ]
                );

                // 6. تنظيف الأسعار والباركودات القديمة التابعة لهذه الوحدة لإعادة بنائها
                ItemBarcode::where('item_unit_id', $itemUnit->id)->forceDelete();
                ItemUnitPrice::where('item_unit_id', $itemUnit->id)->forceDelete();

                // 7. إعادة تسجيل الباركودات المحدثة للوحدة الحالية
                if (!empty($unitData['barcodes'])) {
                    foreach ($unitData['barcodes'] as $barcode) {
                        ItemBarcode::create([
                            'item_id'      => $item->id,
                            'item_unit_id' => $itemUnit->id,
                            'barcode'      => $barcode,
                        ]);
                    }
                }

                // 8. إعادة بناء فئات الأسعار والخصومات المحدثة للوحدة الحالية
                if (!empty($unitData['prices'])) {
                    foreach ($unitData['prices'] as $priceData) {
                        ItemUnitPrice::create([
                            'item_id'             => $item->id,
                            'item_unit_id'        => $itemUnit->id,
                            'price_list_id'       => $priceData['price_list_id'],
                            'discount_percentage' => $priceData['discount_percentage'] ?? 0,
                            'price'               => $priceData['price'],
                        ]);
                    }
                }
            }

            return $item->load(['units.unit', 'units.barcodes', 'units.prices.priceList', 'baseUnit', 'category', 'components.childItem', 'purchaseCurrency']);
        });
    }

    /**
     * حذف الصنف وحذف مصفوفاته بشكل أرشيفي ناعم تماشياً مع قواعد حماية التقارير والبيانات
     */
    public function delete(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $item = Item::findOrFail($id);

            ItemBarcode::where('item_id', $item->id)->forceDelete();
            ItemUnitPrice::where('item_id', $item->id)->forceDelete();
            ItemComponent::where('parent_item_id', $item->id)->delete();
            ItemUnit::where('item_id', $item->id)->delete();

            return (bool) $item->delete();
        });
    }

    // =========================================================================
    // --- محركات القراءة والبحث والمخزون اللحظي (Stock & Search Engines) ---
    // =========================================================================

    /**
     * جلب قائمة الأصناف المفلترة مع دمج الكمية اللحظية وحد الطلب والمكونات التجميعية والتشغيلات المتاحة
     */
    public function searchWithStock(array $filters, ?int $storeId)
    {
        $onlyInStock = filter_var($filters['only_in_stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $forSale = filter_var($filters['for_sale'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $includeZeroBatches = !$forSale && filter_var($filters['include_zero_batches'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $today = Carbon::today()->toDateString();

        $relations = [
            'units.unit',
            'units.barcodes',
            'units.prices.priceList',
            'baseUnit',
            'category',
            'purchaseCurrency',
            'components.childItem',
            'stocks' => function ($q) use ($storeId) {
                $q->with('store');
                if ($storeId) {
                    $q->where('store_id', $storeId);
                }
            },
        ];

        // تحميل التشغيلات المتاحة مرتبة حسب الأقرب انتهاءً للصلاحية (FEFO) فقط عند تفعيل نظام الباتش
        // وفي شاشة التسوية الجردية (include_zero_batches) تُجلب التشغيلات الصفرية أيضاً لإتاحة التسوية بالزيادة
        if ($batchesEnabled) {
            $relations['batches'] = function ($q) use ($storeId, $forSale, $includeZeroBatches, $blockExpired, $today) {
                $q->with(['store', 'item.baseUnit', 'item.units.unit']);
                if ($storeId) {
                    $q->where('store_id', $storeId);
                }
                $q->where('is_active', true);

                if (!$includeZeroBatches) {
                    $q->where('current_quantity', '>', 0.0001);
                }

                if ($forSale && $blockExpired) {
                    $q->whereDate('expiry_date', '>=', $today);
                }

                $q->orderBy('expiry_date', 'asc')
                  ->orderBy('id', 'asc');
            };
        }

        $query = Item::with($relations)
        ->when($storeId, function ($query) use ($storeId) {
            $query->withSum(['stocks as current_stock' => function ($q) use ($storeId) {
                $q->where('store_id', $storeId);
            }], 'current_quantity');
        })
        ->when($onlyInStock && $storeId, function ($query) use ($storeId, $batchesEnabled, $blockExpired, $today) {
            $query->where(function ($stockQuery) use ($storeId, $batchesEnabled, $blockExpired, $today) {
                // 1. الأصناف العادية
                $stockQuery->where(function ($regularQuery) use ($storeId, $batchesEnabled, $blockExpired, $today) {
                    $regularQuery->where(function ($typeQuery) {
                        $typeQuery->where('is_composite', false)
                                  ->orWhereNull('is_composite');
                    });

                    if ($batchesEnabled) {
                        $regularQuery->where(function ($batchOrStandardQuery) use ($storeId, $blockExpired, $today) {
                            // أ. أصناف خاضعة للباتش: يشترط توفر تشغيلة نشطة صالحة برصيد > 0
                            $batchOrStandardQuery->where(function ($batchItemQ) use ($storeId, $blockExpired, $today) {
                                $batchItemQ->where('item_type', '!=', 'service')
                                    ->where('track_batches', true)
                                    ->whereHas('batches', function ($bq) use ($storeId, $blockExpired, $today) {
                                        $bq->where('store_id', $storeId)
                                           ->where('is_active', true)
                                           ->where('current_quantity', '>', 0.0001);

                                        if ($blockExpired) {
                                            $bq->whereDate('expiry_date', '>=', $today);
                                        }
                                    });
                            })
                            // ب. أصناف غير خاضعة للباتش: فحص جدول المخزون الإجمالي المعتاد
                            ->orWhere(function ($nonBatchItemQ) use ($storeId) {
                                $nonBatchItemQ->where(function ($flagQ) {
                                    $flagQ->where('item_type', 'service')
                                          ->orWhere('track_batches', false);
                                })
                                ->whereHas('stocks', function ($sq) use ($storeId) {
                                    $sq->where('store_id', $storeId)
                                       ->where('current_quantity', '>', 0);
                                });
                            });
                        });
                    } else {
                        $regularQuery->whereHas('stocks', function ($q) use ($storeId) {
                            $q->where('store_id', $storeId)
                              ->where('current_quantity', '>', 0);
                        });
                    }
                })
                // 2. الأصناف التجميعية: تتوفر لها مكونات وكل مكوناتها برصيد أكبر من صفر في نفس المخزن
                ->orWhere(function ($compositeQuery) use ($storeId) {
                    $compositeQuery->where('is_composite', true)
                        ->whereHas('components')
                        ->whereDoesntHave('components', function ($compQuery) use ($storeId) {
                            $compQuery->whereDoesntHave('childItem.stocks', function ($sQuery) use ($storeId) {
                                $sQuery->where('store_id', $storeId)
                                       ->where('current_quantity', '>', 0);
                            });
                        });
                });
            });
        })
        ->when(isset($filters['search']), function ($query) use ($filters) {
            $query->where(function ($subQuery) use ($filters) {
                $subQuery->where('name', 'like', '%' . $filters['search'] . '%')
                         ->orWhereHas('barcodes', function ($q) use ($filters) {
                             $q->where('barcode', $filters['search']);
                         });
            });
        })
        ->when(isset($filters['item_type']), function ($query) use ($filters) {
            $query->where('item_type', $filters['item_type']);
        })
        ->when(isset($filters['category_id']), function ($query) use ($filters) {
            $query->where('category_id', $filters['category_id']);
        })
        ->when(isset($filters['purchase_currency_id']), function ($query) use ($filters) {
            $query->where('purchase_currency_id', $filters['purchase_currency_id']);
        })
        ->when(isset($filters['pricing_policy']), function ($query) use ($filters) {
            $query->where('pricing_policy', $filters['pricing_policy']);
        })
        ->when(isset($filters['is_active']), function ($query) use ($filters) {
            $query->where('is_active', $filters['is_active']);
        })
        ->when(filter_var($filters['stockable_only'] ?? false, FILTER_VALIDATE_BOOLEAN), function ($query) {
            $query->where('item_type', '!=', 'service')
                ->where(function ($q) {
                    $q->where('is_composite', false)->orWhereNull('is_composite');
                });
        })
        ->when(
            filter_var($filters['uncounted_only'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && !empty($filters['draft_type'])
            && !empty($filters['draft_id']),
            function ($query) use ($filters, $storeId) {
                $draftId = (int) $filters['draft_id'];
                if ($filters['draft_type'] === 'opening_stock') {
                    $query->whereNotIn('id', function ($sub) use ($draftId, $storeId) {
                        $sub->select('opening_stock_items.item_id')
                            ->from('opening_stock_items')
                            ->join('opening_stocks', 'opening_stocks.id', '=', 'opening_stock_items.opening_stock_id')
                            ->where('opening_stocks.id', $draftId)
                            ->where('opening_stocks.status', 'draft')
                            ->whereNull('opening_stocks.deleted_at')
                            ->when($storeId, fn ($sq) => $sq->where('opening_stocks.store_id', $storeId));
                    });
                } elseif ($filters['draft_type'] === 'stock_adjustment') {
                    $query->whereNotIn('id', function ($sub) use ($draftId, $storeId) {
                        $sub->select('stock_adjustment_items.item_id')
                            ->from('stock_adjustment_items')
                            ->join('stock_adjustments', 'stock_adjustments.id', '=', 'stock_adjustment_items.stock_adjustment_id')
                            ->where('stock_adjustments.id', $draftId)
                            ->where('stock_adjustments.status', 'draft')
                            ->whereNull('stock_adjustments.deleted_at')
                            ->when($storeId, fn ($sq) => $sq->where('stock_adjustments.store_id', $storeId));
                    });
                }
            }
        )
        ->latest();

        return (isset($filters['all']) || request()->has('all')) ? $query->get() : $query->paginate(15);
    }

    /**
     * جلب خارطة كميات المخزون اللحظية مباشرة من جدول المخزن لسرعة أداء مطلقة وتفادي الـ N+1
     */
    public function refreshStockLevels(int $storeId, array $itemIds): array
    {
        return DB::table('item_stocks')
            ->where('store_id', $storeId)
            ->whereIn('item_id', $itemIds)
            ->pluck('current_quantity', 'item_id')
            ->toArray();
    }

    /**
     * تحديث أو إنشاء حد الطلب لصنف معين داخل مخزن محدد بأمان كامل وتوافقية مع الـ Casts
     */
    public function updateReorderLevel(int $itemId, int $storeId, float $reorderLevel): ItemStock
    {
        return DB::transaction(function () use ($itemId, $storeId, $reorderLevel) {
            $item = Item::with('units')->findOrFail($itemId);
            $store = Store::find($storeId);

            // تحويل حد الطلب إلى الوحدة الأساسية باستخدام أصغر وحدة جملة مسموحة عند تفعيل وضع الجملة
            $baseReorderLevel = $reorderLevel;
            if ($store && $store->wholesale_only) {
                $wholesaleUnit = app(StoreUnitPolicyService::class)->resolveMinWholesaleUnit($item);
                $factor = (float) ($wholesaleUnit && $wholesaleUnit->conversion_factor > 0 ? $wholesaleUnit->conversion_factor : 1.0);
                $baseReorderLevel = round($reorderLevel * $factor, 4);
            }

            $stock = ItemStock::where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->first();

            if ($stock) {
                $stock->update([
                    'reorder_level' => $baseReorderLevel,
                ]);
            } else {
                $stock = ItemStock::create([
                    'item_id'          => $itemId,
                    'store_id'         => $storeId,
                    'reorder_level'    => $baseReorderLevel,
                    'current_quantity' => 0.00,
                ]);
            }

            return $stock;
        });
    }
}