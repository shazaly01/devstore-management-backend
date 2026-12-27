<?php

namespace App\Services\Pricing;

use App\Models\Item;
use App\Models\ItemPriceHistory;
use App\Models\ItemPriceHistoryMain;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class QuickItemPricingService
{
    private const EPSILON = 0.009;
    private const COST_EPSILON = 0.00005;

    /** الجداول التي تحسب كمياتها بمعامل الوحدة، فلا يتغير المعامل بعد ظهور الوحدة في أي منها ولو في مسودة */
    private const UNIT_USAGE_COLUMNS = [
        'item_movements'         => 'item_unit_id',
        'sale_items'             => 'item_unit_id',
        'purchase_items'         => 'item_unit_id',
        'opening_stock_items'    => 'item_unit_id',
        'stock_adjustment_items' => 'item_unit_id',
        'stock_transfer_items'   => 'item_unit_id',
        'material_consumptions'  => 'item_unit_id',
        'item_disassemblies'     => 'source_item_unit_id',
        'item_disassembly_items' => 'item_unit_id',
    ];

    /**
     * تعديل أسعار بيع الصنف (السعر الأساسي وفئات الأسعار) وتكلفة وحداته ومعاملاتها وهامش ربحه دون لمس باركوداته،
     * مع تسجيل كل تغيير في سجل الأسعار بدفعة واحدة قابلة للتراجع
     *
     * @param array<int, array{item_unit_id: int, price_list_id?: int|null, old_price?: float|null, price: float}> $changes
     * @param array<int, array{item_unit_id: int, old_cost?: float, cost?: float, old_conversion_factor?: float, conversion_factor?: float}> $unitChanges
     */
    public function update(Item $item, array $changes, int $userId, array $unitChanges = [], ?float $profitMargin = null): Item
    {
        return DB::transaction(function () use ($item, $changes, $userId, $unitChanges, $profitMargin) {
            $item = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $units = ItemUnit::where('item_id', $item->id)->lockForUpdate()->get()->keyBy('id');
            $listPrices = ItemUnitPrice::where('item_id', $item->id)
                ->whereIn('item_unit_id', $units->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy(fn ($row) => $row->item_unit_id . '-' . $row->price_list_id);

            // حالة كل وحدة قبل التعديل: مرجع السجل والتراجع
            $before = $units->map(fn (ItemUnit $unit) => [
                'price'  => (float) $unit->price,
                'cost'   => (float) $unit->cost,
                'factor' => (float) $unit->conversion_factor,
            ]);

            $touchedUnitIds = $this->applyUnitChanges($item, $units, $unitChanges);
            $listRecords = [];

            foreach ($changes as $change) {
                $unit = $units->get((int) $change['item_unit_id']);
                if (!$unit) {
                    $this->failStale();
                }

                $listId = !empty($change['price_list_id']) ? (int) $change['price_list_id'] : null;
                $row = $listId ? $listPrices->get($unit->id . '-' . $listId) : $unit;
                $currentPrice = $row ? (float) $row->price : null;
                $oldPrice = isset($change['old_price']) ? (float) $change['old_price'] : null;
                $newPrice = round((float) $change['price'], 4);

                if (($currentPrice === null) !== ($oldPrice === null)
                    || abs((float) $currentPrice - (float) $oldPrice) > self::EPSILON) {
                    $this->failStale();
                }

                if ($currentPrice !== null && abs($newPrice - $currentPrice) <= self::EPSILON) {
                    continue;
                }

                if ($row) {
                    $row->update(['price' => $newPrice]);
                } else {
                    $row = ItemUnitPrice::create([
                        'item_id'             => $item->id,
                        'item_unit_id'        => $unit->id,
                        'price_list_id'       => $listId,
                        'discount_percentage' => 0,
                        'price'               => $newPrice,
                    ]);
                    $listPrices->put($unit->id . '-' . $listId, $row);
                }

                if ($listId) {
                    $listRecords[] = ['unit' => $unit, 'list_id' => $listId, 'old' => $currentPrice ?? 0.0, 'new' => $newPrice];
                } else {
                    $touchedUnitIds[] = $unit->id;
                }
            }

            $oldMargin = round((float) $item->profit_margin, 2);
            $newMargin = $profitMargin !== null ? round($profitMargin, 2) : $oldMargin;
            $marginChanged = abs($newMargin - $oldMargin) > self::EPSILON;
            if ($marginChanged) {
                $item->update(['profit_margin' => $newMargin]);
            }

            $touchedUnitIds = array_values(array_unique($touchedUnitIds));
            // هامش الربح يُسجل على سطر وحدة واحدة، فإن لم تتغير أي وحدة يُسجل على أصغرها
            if ($marginChanged && empty($touchedUnitIds) && $units->isNotEmpty()) {
                $touchedUnitIds[] = $units->sortBy('conversion_factor')->first()->id;
            }

            if (!empty($touchedUnitIds) || !empty($listRecords)) {
                $this->recordHistory($item, $units, $before, $touchedUnitIds, $listRecords, $marginChanged ? [$oldMargin, $newMargin] : null, $userId);
            }

            return $item->fresh()->load(['units.unit', 'units.barcodes', 'units.prices.priceList', 'baseUnit', 'category', 'components.childItem', 'purchaseCurrency']);
        });
    }

    /**
     * الوحدات التي ظهرت في أي مستند أو حركة، ولو كان مسودة أو محذوفاً
     *
     * @param array<int, int> $itemUnitIds
     * @return array<int, int>
     */
    public function usedUnitIds(array $itemUnitIds): array
    {
        $used = [];
        foreach (self::UNIT_USAGE_COLUMNS as $table => $column) {
            $remaining = array_values(array_diff($itemUnitIds, $used));
            if (empty($remaining)) {
                break;
            }

            $found = DB::table($table)->whereIn($column, $remaining)->distinct()->pluck($column)->map(fn ($id) => (int) $id)->all();
            $used = array_merge($used, $found);
        }

        return $used;
    }

    /**
     * تطبيق تغييرات التكلفة ومعامل التحويل، مع كشف تعديل مستخدم آخر وحماية الوحدات المستخدمة
     *
     * @return array<int, int> معرفات الوحدات التي تغيرت فعلاً
     */
    private function applyUnitChanges(Item $item, Collection $units, array $unitChanges): array
    {
        $touched = [];

        foreach ($unitChanges as $change) {
            $unit = $units->get((int) $change['item_unit_id']);
            if (!$unit) {
                $this->failStale();
            }

            $updates = [];

            if (isset($change['conversion_factor'])) {
                $currentFactor = (float) $unit->conversion_factor;
                $newFactor = round((float) $change['conversion_factor'], 4);

                if (abs($currentFactor - (float) $change['old_conversion_factor']) > 0.0001) {
                    $this->failStale();
                }

                if (abs($newFactor - $currentFactor) > 0.00005) {
                    $this->ensureFactorEditable($item, $unit);
                    $updates['conversion_factor'] = $newFactor;
                }
            }

            if (isset($change['cost'])) {
                $currentCost = (float) $unit->cost;
                $newCost = round((float) $change['cost'], 4);

                if (abs($currentCost - (float) $change['old_cost']) > self::EPSILON) {
                    $this->failStale();
                }

                if (abs($newCost - $currentCost) > self::COST_EPSILON) {
                    $updates['cost'] = $newCost;
                    if ($item->purchase_currency_id) {
                        $updates['foreign_cost'] = $this->resolveForeignCost($item, $unit, $newCost);
                    }
                }
            }

            if (!empty($updates)) {
                $unit->update($updates);
                $touched[] = $unit->id;
            }
        }

        return $touched;
    }

    private function ensureFactorEditable(Item $item, ItemUnit $unit): void
    {
        if ((int) $unit->unit_id === (int) $item->base_unit_id) {
            throw ValidationException::withMessages([
                'units' => ['معامل الوحدة الأساسية ثابت ولا يمكن تغييره.'],
            ]);
        }

        if (!empty($this->usedUnitIds([$unit->id]))) {
            throw ValidationException::withMessages([
                'units' => ["لا يمكن تغيير معامل وحدة [{$unit->unit?->name}] لأنها مستخدمة في فواتير أو حركات مخزنية سابقة."],
            ]);
        }
    }

    /**
     * التكلفة الأجنبية تتبع المحلية بنفس النسبة، وإن لم تكن مسجلة تُشتق من آخر سعر صرف
     */
    private function resolveForeignCost(Item $item, ItemUnit $unit, float $newCost): ?float
    {
        if ((float) $unit->foreign_cost > 0 && (float) $unit->cost > 0) {
            return round((float) $unit->foreign_cost * $newCost / (float) $unit->cost, 4);
        }

        $rate = (float) ($item->purchaseCurrency?->latestExchangeRate?->rate ?? 0);

        return $rate > 0 ? round($newCost / $rate, 4) : $unit->foreign_cost;
    }

    /**
     * @param array<int, int> $touchedUnitIds
     * @param array<int, array{unit: ItemUnit, list_id: int, old: float, new: float}> $listRecords
     * @param array{0: float, 1: float}|null $margins
     */
    private function recordHistory(Item $item, Collection $units, Collection $before, array $touchedUnitIds, array $listRecords, ?array $margins, int $userId): void
    {
        $affectedUnitIds = array_values(array_unique(array_merge(
            $touchedUnitIds,
            array_map(fn ($record) => $record['unit']->id, $listRecords)
        )));

        $main = ItemPriceHistoryMain::create([
            'batch_code'  => 'PRC-' . date('Ymd') . '-' . strtoupper(Str::random(5)),
            'category_id' => $item->category_id,
            'change_type' => 'manual',
            'items_count' => count($affectedUnitIds),
            'notes'       => "تعديل سريع لأسعار الصنف: {$item->name}",
            'user_id'     => $userId,
        ]);

        $now = now();
        $batchUuid = (string) Str::uuid();
        $makeRecord = function (ItemUnit $unit, ?int $listId, float $old, float $new, ?array $margins) use ($main, $batchUuid, $item, $before, $userId, $now) {
            $state = $before->get($unit->id);

            return [
                'item_price_history_main_id' => $main->id,
                'batch_id'          => $batchUuid,
                'item_id'           => $item->id,
                'item_unit_id'      => $unit->id,
                'price_list_id'     => $listId,
                'old_price'         => $old,
                'new_price'         => $new,
                'old_cost'          => $state['cost'],
                'new_cost'          => (float) $unit->cost,
                'old_profit_margin' => $margins[0] ?? null,
                'new_profit_margin' => $margins[1] ?? null,
                'conversion_factor' => $state['factor'],
                'change_percentage' => $old > 0 ? $this->percentage($new, $old) : 0.0,
                'change_type'       => 'manual',
                'user_id'           => $userId,
                'notes'             => 'تعديل سريع من قائمة الأصناف',
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        };

        $records = [];
        foreach ($touchedUnitIds as $index => $unitId) {
            $unit = $units->get($unitId);
            $records[] = $makeRecord($unit, null, $before->get($unitId)['price'], (float) $unit->price, $index === 0 ? $margins : null);
        }
        foreach ($listRecords as $record) {
            $records[] = $makeRecord($record['unit'], $record['list_id'], $record['old'], $record['new'], null);
        }

        ItemPriceHistory::insert($records);
        $this->syncDiscounts($affectedUnitIds);
    }

    /**
     * مطابقة نسبة خصم كل فئة مع سعرها الفعلي حتى يتبعها التسعير الجماعي بنفس النسبة.
     * النسبة السالبة تعني أن سعر الفئة أعلى من السعر الأساسي
     *
     * @param array<int, int> $itemUnitIds
     */
    public function syncDiscounts(array $itemUnitIds): void
    {
        $units = ItemUnit::with('prices')->whereIn('id', $itemUnitIds)->get();

        foreach ($units as $unit) {
            $basePrice = (float) $unit->price;

            foreach ($unit->prices as $row) {
                $discount = $basePrice > 0 && (float) $row->price > 0
                    ? max(-999.99, -$this->percentage((float) $row->price, $basePrice))
                    : 0.0;

                if (abs($discount - (float) $row->discount_percentage) > 0.001) {
                    $row->update(['discount_percentage' => $discount]);
                }
            }
        }
    }

    private function percentage(float $new, float $old): float
    {
        return min(999999.99, round((($new - $old) / $old) * 100, 2));
    }

    private function failStale(): never
    {
        throw ValidationException::withMessages([
            'prices' => ['تغيّرت أسعار هذا الصنف من مستخدم آخر. تم تحديث الأسعار المعروضة، راجعها ثم احفظ من جديد.'],
        ]);
    }
}
