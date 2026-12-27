<?php

namespace App\Services\Pricing;

use App\Models\Item;
use App\Models\ItemPriceHistory;
use App\Models\ItemPriceHistoryMain;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class QuickItemPricingService
{
    private const EPSILON = 0.009;

    /**
     * تعديل أسعار بيع الصنف فقط (السعر الأساسي وفئات الأسعار) دون لمس وحداته أو باركوداته أو تكلفته،
     * مع تسجيل كل تغيير في سجل الأسعار بدفعة واحدة قابلة للتراجع
     */
    public function update(Item $item, array $changes, int $userId): Item
    {
        return DB::transaction(function () use ($item, $changes, $userId) {
            $units = ItemUnit::where('item_id', $item->id)->lockForUpdate()->get()->keyBy('id');
            $listPrices = ItemUnitPrice::where('item_id', $item->id)
                ->whereIn('item_unit_id', $units->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy(fn ($row) => $row->item_unit_id . '-' . $row->price_list_id);

            $now = now();
            $batchUuid = (string) Str::uuid();
            $records = [];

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

                $records[] = [
                    'batch_id'          => $batchUuid,
                    'item_id'           => $item->id,
                    'item_unit_id'      => $unit->id,
                    'price_list_id'     => $listId,
                    'old_price'         => $currentPrice ?? 0,
                    'new_price'         => $newPrice,
                    'old_cost'          => (float) $unit->cost,
                    'new_cost'          => (float) $unit->cost,
                    'change_percentage' => $currentPrice > 0 ? $this->percentage($newPrice, $currentPrice) : 0.0,
                    'change_type'       => 'manual',
                    'user_id'           => $userId,
                    'notes'             => 'تعديل سريع من قائمة الأصناف',
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ];
            }

            if (!empty($records)) {
                $touchedUnitIds = array_values(array_unique(array_column($records, 'item_unit_id')));

                $main = ItemPriceHistoryMain::create([
                    'batch_code'  => 'PRC-' . date('Ymd') . '-' . strtoupper(Str::random(5)),
                    'category_id' => $item->category_id,
                    'change_type' => 'manual',
                    'items_count' => count($touchedUnitIds),
                    'notes'       => "تعديل سريع لأسعار الصنف: {$item->name}",
                    'user_id'     => $userId,
                ]);

                ItemPriceHistory::insert(array_map(
                    fn ($record) => ['item_price_history_main_id' => $main->id] + $record,
                    $records
                ));

                $this->syncDiscounts($touchedUnitIds);
            }

            return $item->fresh()->load(['units.unit', 'units.barcodes', 'units.prices.priceList', 'baseUnit', 'category', 'components.childItem', 'purchaseCurrency']);
        });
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
