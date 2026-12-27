<?php

namespace App\Services\Pricing;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemPriceHistory;
use App\Models\ItemPriceHistoryMain;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BulkRepricingService
{
    public function __construct(
        protected PricingEngineService $pricingEngine,
        protected RoundingService $roundingService
    ) {}

    /**
     * توليد جدول المعاينة لعملية إعادة التسعير الجماعي مع معالجة وراثة التكلفة للوحدات
     */
    public function preview(array $filters): array
    {
        return $this->previewWithSummary($filters)['items'];
    }

    /**
     * توليد جدول المعاينة مع ملخص إحصائي واضح للمستبعدين والمتأثرين لمنع خلط العملات
     */
    public function previewWithSummary(array $filters): array
    {
        $query = Item::query()
            ->with(['category', 'units.unit', 'purchaseCurrency'])
            ->where('is_active', true);

        if (!empty($filters['category_id'])) {
            $category = Category::find($filters['category_id']);
            if ($category) {
                $categoryIds = Category::query()
                    ->where('id', $category->id)
                    ->when(!empty($category->path), function ($q) use ($category) {
                        $q->orWhere('path', 'like', $category->path . '%');
                    })
                    ->pluck('id');
                $query->whereIn('category_id', $categoryIds);
            }
        }

        $previewData = [];
        $exchangeRate = isset($filters['exchange_rate']) ? (float) $filters['exchange_rate'] : 1.0;
        $criterionType = $filters['criterion_type'] ?? 'exchange_rate';
        $currencyId = !empty($filters['currency_id']) ? (int) $filters['currency_id'] : null;
        $onlyLinkedCurrency = array_key_exists('only_linked_currency', $filters)
            ? filter_var($filters['only_linked_currency'], FILTER_VALIDATE_BOOLEAN)
            : ($criterionType === 'exchange_rate');
        $pricingPolicyFilter = !empty($filters['pricing_policy']) ? (string) $filters['pricing_policy'] : 'all';
        $filterRoundingRule = $filters['rounding_rule'] ?? 'none';

        $summary = [
            'total_scanned_items'           => 0,
            'included_items_count'          => 0,
            'included_units_count'          => 0,
            'excluded_other_currency_items' => 0,
            'excluded_no_foreign_cost_items'=> 0,
            'excluded_by_policy_items'      => 0,
            'excluded_zero_cost_units'      => 0,
            'price_changed_count'           => 0,
            'price_increase_count'          => 0,
            'price_decrease_count'          => 0,
            'below_min_margin_count'        => 0,
            'negative_margin_count'         => 0,
        ];

        $includedItemIds = [];

        $query->chunk(100, function ($items) use (
            &$previewData,
            &$summary,
            &$includedItemIds,
            $filters,
            $exchangeRate,
            $criterionType,
            $currencyId,
            $onlyLinkedCurrency,
            $pricingPolicyFilter,
            $filterRoundingRule
        ) {
            foreach ($items as $item) {
                $summary['total_scanned_items']++;

                $itemPolicy = $item->pricing_policy ?? 'manual';
                if ($pricingPolicyFilter !== 'all' && $itemPolicy !== $pricingPolicyFilter) {
                    $summary['excluded_by_policy_items']++;
                    continue;
                }

                // منع خلط العملات عند التسعير بمعيار سعر الصرف
                if ($criterionType === 'exchange_rate' && $onlyLinkedCurrency) {
                    if (!$item->purchase_currency_id) {
                        $summary['excluded_no_foreign_cost_items']++;
                        continue;
                    }
                    if ($currencyId !== null && (int) $item->purchase_currency_id !== $currencyId) {
                        $summary['excluded_other_currency_items']++;
                        continue;
                    }
                }

                $itemRoundingRule = $item->rounding_rule ?? 'none';
                $roundingRule = $filterRoundingRule === 'item_default'
                    ? $itemRoundingRule
                    : $filterRoundingRule;

                $foreignCurrencyCode = $item->purchaseCurrency ? $item->purchaseCurrency->code : null;
                $minMargin = (float) ($item->min_margin_percentage ?? 0);

                // استخراج التكلفة الأجنبية للوحدة الأساسية كمرجع للوحدات الفرعية
                $baseUnit = $item->units->firstWhere('unit_id', $item->base_unit_id)
                    ?: $item->units->firstWhere('conversion_factor', 1.0)
                    ?: $item->units->first();

                $baseForeignCost = ($baseUnit && $baseUnit->foreign_cost !== null && (float) $baseUnit->foreign_cost > 0)
                    ? (float) $baseUnit->foreign_cost
                    : null;

                // اعتماد الهامش المناسب وفق المعيار المختار مع الاحتفاظ بهامش بطاقة الصنف الأصلي للعرض
                $itemProfitMargin = (float) $item->profit_margin;
                if ($criterionType === 'target_margin') {
                    $profitMargin = isset($filters['target_margin']) && $filters['target_margin'] !== '' && $filters['target_margin'] !== null
                        ? (float) $filters['target_margin']
                        : $itemProfitMargin;
                } elseif (isset($filters['profit_margin']) && $filters['profit_margin'] !== '' && $filters['profit_margin'] !== null) {
                    $profitMargin = (float) $filters['profit_margin'];
                } else {
                    $profitMargin = $itemProfitMargin;
                }

                $itemHasIncludedUnit = false;
                $itemSkippedForNoForeignCost = false;

                foreach ($item->units as $itemUnit) {
                    $currentPrice = (float) $itemUnit->price;
                    $currentCost  = (float) $itemUnit->cost;

                    // احتساب التكلفة الأجنبية: إما المسجلة مباشرة على الوحدة أو المستنتجة من معامل التحويل
                    $foreignCost = null;
                    if ($item->purchase_currency_id) {
                        if ($itemUnit->foreign_cost !== null && (float) $itemUnit->foreign_cost > 0) {
                            $foreignCost = (float) $itemUnit->foreign_cost;
                        } elseif ($baseForeignCost !== null) {
                            $factor = (float) ($itemUnit->conversion_factor ?: 1.0);
                            $foreignCost = round($baseForeignCost * $factor, 4);
                        }
                    }

                    // استبعاد الوحدات التي تفتقر لتكلفة أجنبية عند التسعير بسعر الصرف لتجنب تقريب أسعار غير متأثرة
                    if ($criterionType === 'exchange_rate' && $onlyLinkedCurrency && ($foreignCost === null || $foreignCost <= 0)) {
                        $itemSkippedForNoForeignCost = true;
                        continue;
                    }

                    $canRecalculate = match ($criterionType) {
                        'exchange_rate' => ($foreignCost !== null && $foreignCost > 0 && $exchangeRate > 0),
                        'percentage'    => ($currentCost > 0),
                        'target_margin' => ($currentCost > 0),
                        default         => false,
                    };

                    if (!$canRecalculate) {
                        $summary['excluded_zero_cost_units']++;
                        $suggestedPrice = $currentPrice;
                        $expectedCost = $currentCost;
                    } else {
                        $params = [
                            'foreign_cost'  => $foreignCost ?? 0.0,
                            'exchange_rate' => $exchangeRate,
                            'profit_margin' => $profitMargin,
                            'percentage'    => isset($filters['percentage']) ? (float) $filters['percentage'] : 0.0,
                            'target_margin' => isset($filters['target_margin']) ? (float) $filters['target_margin'] : 0.0,
                        ];

                        $suggestedPrice = $this->pricingEngine->calculateSuggestedPrice(
                            $currentPrice,
                            $currentCost,
                            $criterionType,
                            $params,
                            $roundingRule
                        );

                        // احتساب التكلفة المتوقعة الجديدة بناءً على المعيار المختار
                        $expectedCost = match ($criterionType) {
                            'exchange_rate' => ($foreignCost !== null) ? round($foreignCost * $exchangeRate, 2) : $currentCost,
                            'percentage'    => round($currentCost * (1 + (((float) ($filters['percentage'] ?? 0.0)) / 100)), 2),
                            default         => $currentCost,
                        };
                    }

                    $currentMargin = $this->pricingEngine->calculateMarginPercentage($currentPrice, $currentCost);
                    $expectedMargin = $this->pricingEngine->calculateMarginPercentage($suggestedPrice, $expectedCost);

                    $isNegativeMargin = $expectedCost > 0 && $expectedMargin <= 0;
                    $isBelowMinMargin = $expectedCost > 0 && $minMargin > 0 && $expectedMargin < $minMargin;
                    $priceChanged = abs($suggestedPrice - $currentPrice) > 0.009;
                    $costChanged = abs($expectedCost - $currentCost) > 0.009;

                    $itemHasIncludedUnit = true;
                    $includedItemIds[$item->id] = true;
                    $summary['included_units_count']++;

                    if ($priceChanged) {
                        $summary['price_changed_count']++;
                        if ($suggestedPrice > $currentPrice) {
                            $summary['price_increase_count']++;
                        } else {
                            $summary['price_decrease_count']++;
                        }
                    }

                    if ($isNegativeMargin) {
                        $summary['negative_margin_count']++;
                    }
                    if ($isBelowMinMargin) {
                        $summary['below_min_margin_count']++;
                    }

                    $previewData[] = [
                        'item_id'                    => $item->id,
                        'item_name'                  => $item->name,
                        'category_id'                => $item->category_id,
                        'category_name'              => $item->category ? $item->category->name : '',
                        'item_unit_id'               => $itemUnit->id,
                        'unit_name'                  => $itemUnit->unit ? $itemUnit->unit->name : '',
                        'conversion_factor'          => (float) $itemUnit->conversion_factor,
                        'current_price'              => $currentPrice,
                        'current_cost'               => $currentCost,
                        'reference_foreign_cost'     => $foreignCost,
                        'purchase_currency_id'       => $item->purchase_currency_id,
                        'foreign_currency_code'      => $foreignCurrencyCode,
                        'suggested_price'            => $suggestedPrice,
                        'expected_cost'              => $expectedCost,
                        'profit_margin'              => $profitMargin,
                        'item_profit_margin'         => $itemProfitMargin,
                        'min_margin_percentage'      => $minMargin,
                        'current_margin_percentage'  => $currentMargin,
                        'expected_margin_percentage' => $expectedMargin,
                        'is_negative_margin'         => $isNegativeMargin,
                        'is_below_min_margin'        => $isBelowMinMargin,
                        'price_changed'              => $priceChanged,
                        'cost_changed'               => $costChanged,
                        'pricing_policy'             => $itemPolicy,
                        'rounding_rule'              => $roundingRule,
                        'item_rounding_rule'         => $itemRoundingRule,
                    ];
                }

                if (!$itemHasIncludedUnit && $itemSkippedForNoForeignCost) {
                    $summary['excluded_no_foreign_cost_items']++;
                }
            }
        });

        $summary['included_items_count'] = count($includedItemIds);

        return [
            'items'   => $previewData,
            'summary' => $summary,
        ];
    }

    /**
     * تطبيق واعتماد الأسعار الجديدة مع إنشاء سجل رأس الدفعة وتوثيق الحركات التابعة لها
     */
    public function apply(array $data, int $userId): array
    {
        return DB::transaction(function () use ($data, $userId) {
            $batchUuid = (string) Str::uuid();
            $batchCode = 'PRC-' . date('Ymd') . '-' . strtoupper(Str::random(5));
            $currencyId = $data['currency_id'] ?? null;
            $categoryId = $data['category_id'] ?? null;
            $exchangeRate = isset($data['exchange_rate']) ? (float) $data['exchange_rate'] : null;
            $changeType = $data['change_type'] ?? 'bulk_reprice';
            $updateCost = array_key_exists('update_cost', $data) ? (bool) $data['update_cost'] : true;
            $updateItemMargins = array_key_exists('update_item_margins', $data) ? (bool) $data['update_item_margins'] : false;
            $requestedRoundingRule = $data['rounding_rule'] ?? null;
            $notes = $data['notes'] ?? null;
            $now = now();

            $historyRecords = [];
            $updatedCount = 0;
            $itemMarginChanges = [];
            $selectedMarginUnitByItem = [];

            // تحديد السطر المعتمد لتحديث هامش كل صنف مسبقاً (أولوية للوحدة الأساسية لضمان دقة السجل)
            if ($updateItemMargins) {
                $unitIds = collect($data['items'])->pluck('item_unit_id')->filter()->unique()->all();
                $unitsMap = ItemUnit::with('item')->whereIn('id', $unitIds)->get()->keyBy('id');

                foreach ($data['items'] as $itemData) {
                    if (
                        !isset($itemData['profit_margin'])
                        || $itemData['profit_margin'] === null
                        || $itemData['profit_margin'] === ''
                    ) {
                        continue;
                    }

                    $u = $unitsMap->get($itemData['item_unit_id'] ?? null);
                    if (!$u || !$u->item) {
                        continue;
                    }

                    $isBaseUnit = ((int) $u->unit_id === (int) $u->item->base_unit_id)
                        || abs((float) $u->conversion_factor - 1.0) < 0.0001;

                    if ($isBaseUnit || !isset($selectedMarginUnitByItem[$u->item_id])) {
                        $selectedMarginUnitByItem[$u->item_id] = [
                            'item_unit_id' => $u->id,
                            'old_margin'   => round((float) $u->item->profit_margin, 2),
                            'new_margin'   => round(max(0.0, (float) $itemData['profit_margin']), 2),
                        ];
                    }
                }
            }

            // تجهيز رأس الدفعة بعد التأكد من وجود تعديلات فعلية لتجنب أرشفة دفعات فارغة
            $batchMain = null;
            $ensureBatchMain = function () use (&$batchMain, $batchCode, $categoryId, $currencyId, $exchangeRate, $changeType, $notes, $userId) {
                if (!$batchMain) {
                    $batchMain = ItemPriceHistoryMain::create([
                        'batch_code'    => $batchCode,
                        'category_id'   => $categoryId,
                        'currency_id'   => $currencyId,
                        'exchange_rate' => $exchangeRate,
                        'change_type'   => $changeType,
                        'items_count'   => 0,
                        'notes'         => $notes,
                        'user_id'       => $userId,
                    ]);
                }

                return $batchMain;
            };

            foreach ($data['items'] as $itemData) {
                $itemUnit = ItemUnit::with(['prices', 'item'])->find($itemData['item_unit_id']);
                if (!$itemUnit || !$itemUnit->item) {
                    continue;
                }

                $itemModel = $itemUnit->item;
                $oldPrice = (float) $itemUnit->price;
                $newPrice = (float) $itemData['new_price'];
                $oldCost  = (float) $itemUnit->cost;
                $newCost  = $updateCost
                    ? (isset($itemData['new_cost']) && $itemData['new_cost'] !== null ? (float) $itemData['new_cost'] : $oldCost)
                    : $oldCost;

                $priceChanged = abs($newPrice - $oldPrice) > 0.009;
                $costChanged = abs($newCost - $oldCost) > 0.009;

                // توثيق وتحديث هامش الربح في بطاقة الصنف على السطر المعتمد فقط عند تفعيل الخيار الصريح
                $oldProfitMarginForLog = null;
                $newProfitMarginForLog = null;
                if (
                    $updateItemMargins
                    && isset($selectedMarginUnitByItem[$itemModel->id])
                    && (int) $selectedMarginUnitByItem[$itemModel->id]['item_unit_id'] === (int) $itemUnit->id
                ) {
                    $oldMargin = $selectedMarginUnitByItem[$itemModel->id]['old_margin'];
                    $candidateMargin = $selectedMarginUnitByItem[$itemModel->id]['new_margin'];
                    if (abs($candidateMargin - $oldMargin) > 0.009) {
                        $itemMarginChanges[$itemModel->id] = [
                            'old_margin' => $oldMargin,
                            'new_margin' => $candidateMargin,
                        ];
                        $oldProfitMarginForLog = $oldMargin;
                        $newProfitMarginForLog = $candidateMargin;
                    }
                }

                // تحديد قاعدة التقريب لتطبيقها على فئات الأسعار التابعة للوحدة
                $effectiveRoundingRule = match ($requestedRoundingRule) {
                    'item_default' => $itemModel->rounding_rule ?? 'none',
                    null, ''       => 'none',
                    default        => $requestedRoundingRule,
                };

                $priceListUpdates = [];
                foreach ($itemUnit->prices as $unitPrice) {
                    $oldCategoryPrice = (float) $unitPrice->price;
                    $discount = (float) $unitPrice->discount_percentage;
                    // النسبة المحفوظة مقرّبة لخانتين؛ فإن كانت مطابقة للسعرين الحاليين تُستخدم نسبتهما الدقيقة
                    $matchesCurrentPrices = $oldPrice > 0 && $oldCategoryPrice > 0
                        && abs((($oldPrice - $oldCategoryPrice) / $oldPrice) * 100 - $discount) < 0.0051;
                    $rawCategoryPrice = $matchesCurrentPrices
                        ? $newPrice * $oldCategoryPrice / $oldPrice
                        : $newPrice * (1 - ($discount / 100));
                    $newCategoryPrice = $requestedRoundingRule
                        ? $this->roundingService->apply($rawCategoryPrice, $effectiveRoundingRule)
                        : round($rawCategoryPrice, 2);

                    if (abs($newCategoryPrice - $oldCategoryPrice) > 0.009 || $costChanged) {
                        $priceListUpdates[] = [
                            'model'     => $unitPrice,
                            'old_price' => $oldCategoryPrice,
                            'new_price' => $newCategoryPrice,
                        ];
                    }
                }

                $marginChanged = $oldProfitMarginForLog !== null && $newProfitMarginForLog !== null;

                // تخطي السطور التي لم يتغير فيها سعر أو تكلفة أو هامش أو فئة سعر
                if (!$priceChanged && !$costChanged && !$marginChanged && empty($priceListUpdates)) {
                    continue;
                }

                $mainRecord = $ensureBatchMain();

                $changePercentage = $oldPrice > 0
                    ? round((($newPrice - $oldPrice) / $oldPrice) * 100, 2)
                    : 0.0;

                // تجهيز سجل الوحدة للتخزين المجمع وربطه برأس الدفعة
                $historyRecords[] = [
                    'item_price_history_main_id' => $mainRecord->id,
                    'batch_id'                   => $batchUuid,
                    'item_id'                    => $itemUnit->item_id,
                    'item_unit_id'               => $itemUnit->id,
                    'price_list_id'              => null,
                    'old_price'                  => $oldPrice,
                    'new_price'                  => $newPrice,
                    'old_cost'                   => $oldCost,
                    'new_cost'                   => $newCost,
                    'old_profit_margin'          => $oldProfitMarginForLog,
                    'new_profit_margin'          => $newProfitMarginForLog,
                    'conversion_factor'          => (float) $itemUnit->conversion_factor,
                    'currency_id'                => $currencyId,
                    'exchange_rate'              => $exchangeRate,
                    'change_percentage'          => $changePercentage,
                    'change_type'                => $changeType,
                    'user_id'                    => $userId,
                    'notes'                      => $notes,
                    'created_at'                 => $now,
                    'updated_at'                 => $now,
                ];

                // تحديث سعر وتكلفة الوحدة
                if ($priceChanged || $costChanged) {
                    $itemUnit->update([
                        'price' => $newPrice,
                        'cost'  => $newCost,
                    ]);
                }

                // تحديث مصفوفة فئات الأسعار التابعة للوحدة وتجهيز سجلاتها
                foreach ($priceListUpdates as $plUpdate) {
                    $plModel = $plUpdate['model'];
                    $plOld = $plUpdate['old_price'];
                    $plNew = $plUpdate['new_price'];
                    $plChangePct = $plOld > 0
                        ? round((($plNew - $plOld) / $plOld) * 100, 2)
                        : 0.0;

                    $historyRecords[] = [
                        'item_price_history_main_id' => $mainRecord->id,
                        'batch_id'                   => $batchUuid,
                        'item_id'                    => $itemUnit->item_id,
                        'item_unit_id'               => $itemUnit->id,
                        'price_list_id'              => $plModel->price_list_id,
                        'old_price'                  => $plOld,
                        'new_price'                  => $plNew,
                        'old_cost'                   => $oldCost,
                        'new_cost'                   => $newCost,
                        'old_profit_margin'          => null,
                        'new_profit_margin'          => null,
                        'conversion_factor'          => (float) $itemUnit->conversion_factor,
                        'currency_id'                => $currencyId,
                        'exchange_rate'              => $exchangeRate,
                        'change_percentage'          => $plChangePct,
                        'change_type'                => $changeType,
                        'user_id'                    => $userId,
                        'notes'                      => 'تحديث تلقائي تابع لفئة السعر',
                        'created_at'                 => $now,
                        'updated_at'                 => $now,
                    ];

                    if (abs($plNew - $plOld) > 0.009) {
                        $plModel->update([
                            'price' => $plNew,
                        ]);
                    }
                }

                $updatedCount++;
            }

            if (!$batchMain || $updatedCount === 0) {
                return [
                    'main_id'       => null,
                    'batch_code'    => null,
                    'batch_id'      => null,
                    'updated_count' => 0,
                ];
            }

            // تحديث هامش الربح في كروت الأصناف الأساسية فقط عند تفعيل الخيار الصريح
            if ($updateItemMargins) {
                foreach ($itemMarginChanges as $itemId => $marginData) {
                    Item::where('id', $itemId)->update(['profit_margin' => $marginData['new_margin']]);
                }
            }

            // إدخال السجلات التاريخية مجمعة
            if (!empty($historyRecords)) {
                foreach (array_chunk($historyRecords, 250) as $chunk) {
                    ItemPriceHistory::insert($chunk);
                }
            }

            // تحديث إجمالي عدد الوحدات المحدثة فعلياً في رأس الدفعة
            $batchMain->update(['items_count' => $updatedCount]);

            return [
                'main_id'               => $batchMain->id,
                'batch_code'            => $batchCode,
                'batch_id'              => $batchUuid,
                'updated_count'         => $updatedCount,
                'updated_margins_count' => $updateItemMargins ? count($itemMarginChanges) : 0,
            ];
        });
    }
}