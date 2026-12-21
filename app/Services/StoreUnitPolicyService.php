<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Setting;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StoreUnitPolicyService
{
    private const EPSILON = 0.0001;

    /**
     * التحقق السريع مما إذا كان المخزن مخصصاً للجملة فقط
     */
    public function isWholesaleStore(?int $storeId): bool
    {
        if (!$storeId) {
            return false;
        }

        return (bool) Store::whereKey($storeId)->value('wholesale_only');
    }

    /**
     * جلب جميع وحدات الجملة المسموحة للصنف (استبعاد الوحدة الأساسية الصغرى ذات المعامل <= 1) مرتبة تصاعدياً
     *
     * @return Collection<int, ItemUnit>
     */
    public function resolveAllowedWholesaleUnits(Item $item): Collection
    {
        $units = $item->relationLoaded('units')
            ? $item->units
            : $item->units()->with('unit')->get();

        if ($units->isEmpty()) {
            return collect();
        }

        if ($item->item_type === 'service' || $units->count() <= 1) {
            return $units->values();
        }

        $higherUnits = $units->filter(function (ItemUnit $unit) {
            $factor = (float) ($unit->conversion_factor > 0 ? $unit->conversion_factor : 1.0);

            return $factor > 1.0 + self::EPSILON;
        });

        if ($higherUnits->isEmpty()) {
            return $units->values();
        }

        return $higherUnits
            ->sort(function (ItemUnit $a, ItemUnit $b) {
                $factorA = (float) ($a->conversion_factor > 0 ? $a->conversion_factor : 1.0);
                $factorB = (float) ($b->conversion_factor > 0 ? $b->conversion_factor : 1.0);

                if (abs($factorA - $factorB) > self::EPSILON) {
                    return $factorA <=> $factorB;
                }

                return ((int) $b->id) <=> ((int) $a->id);
            })
            ->values();
    }

    /**
     * جلب أصغر وحدة جملة مسموحة للصنف (مثل الدستة للأصناف الثلاثية أو الكرتونة للأصناف الثنائية)
     */
    public function resolveMinWholesaleUnit(Item $item): ?ItemUnit
    {
        return $this->resolveAllowedWholesaleUnits($item)->first();
    }

    /**
     * جلب أكبر وحدة قياس متاحة للصنف (معامل التحويل الأعلى) دون إطلاق استعلام إضافي عند التحميل المسبق
     */
    public function resolveWholesaleUnit(Item $item): ?ItemUnit
    {
        $units = $item->relationLoaded('units')
            ? $item->units
            : $item->units()->with('unit')->get();

        if ($units->isEmpty()) {
            return null;
        }

        return $units
            ->sort(function (ItemUnit $a, ItemUnit $b) {
                $factorA = (float) ($a->conversion_factor > 0 ? $a->conversion_factor : 1.0);
                $factorB = (float) ($b->conversion_factor > 0 ? $b->conversion_factor : 1.0);

                if (abs($factorB - $factorA) > self::EPSILON) {
                    return $factorB <=> $factorA;
                }

                return ((int) $b->id) <=> ((int) $a->id);
            })
            ->values()
            ->first();
    }

    /**
     * تحديد وحدة العرض الفعلية للصنف داخل مخزن محدد (أصغر وحدة جملة مسموحة لمخزن الجملة، وإلا الوحدة الأساسية)
     */
    public function resolveDisplayUnit(Item $item, ?Store $store): ?ItemUnit
    {
        if ($store && $store->wholesale_only) {
            return $this->resolveMinWholesaleUnit($item);
        }

        $units = $item->relationLoaded('units')
            ? $item->units
            : $item->units()->with('unit')->get();

        return $units->first(fn (ItemUnit $u) => (int) $u->unit_id === (int) $item->base_unit_id)
            ?? $units->sortBy('conversion_factor')->first();
    }

    /**
     * التحقق من أن الكمية الأساسية مضاعف تام لمعامل الوحدة دون بواقي كسرية
     */
    public function isExactMultiple(float $baseQuantity, float $factor): bool
    {
        if ($factor <= 1.0 + self::EPSILON) {
            return true;
        }

        $ratio = $baseQuantity / $factor;
        $remainderInBase = abs($ratio - round($ratio)) * $factor;

        return $remainderInBase <= self::EPSILON;
    }

    /**
     * استبعاد الوحدة الأساسية الصغرى داخل مخازن الجملة فقط مع السماح بجميع وحدات الجملة الأعلى
     */
    public function assertAllowedUnitForStore(
        Store $store,
        Item $item,
        ItemUnit $itemUnit,
        string $errorKey = 'items'
    ): void {
        if (!$store->wholesale_only || $item->item_type === 'service') {
            return;
        }

        $allowedUnits = $this->resolveAllowedWholesaleUnits($item);
        if ($allowedUnits->isEmpty()) {
            return;
        }

        $selectedFactor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
        $isAllowed = $allowedUnits->contains(function (ItemUnit $candidate) use ($itemUnit, $selectedFactor) {
            if ((int) $candidate->id === (int) $itemUnit->id) {
                return true;
            }

            $candidateFactor = (float) ($candidate->conversion_factor > 0 ? $candidate->conversion_factor : 1.0);

            return abs($selectedFactor - $candidateFactor) <= self::EPSILON;
        });

        if ($isAllowed) {
            return;
        }

        $allowedNames = $allowedUnits
            ->map(fn (ItemUnit $u) => $this->resolveUnitName($u, $item))
            ->unique()
            ->values();

        $allowedText = $allowedNames->count() === 1
            ? "بوحدة ({$allowedNames->first()})"
            : 'بالوحدات (' . $allowedNames->implode('، ') . ')';

        throw ValidationException::withMessages([
            $errorKey => [
                "عفواً، المخزن ({$store->name}) مخصص للجملة فقط؛ يُسمح بالتعامل {$allowedText} فقط للصنف [{$item->name}].",
            ],
        ]);
    }

    /**
     * منع إدخال كمية غير مكتملة (كسر الوحدة الصغرى) بالتحويل الوارد إلى مخزن جملة فقط
     */
    public function assertTransferQtyFitsDestination(
        Store $toStore,
        Item $item,
        float $baseQuantity,
        string $errorKey = 'items'
    ): void {
        if (!$toStore->wholesale_only || $item->item_type === 'service') {
            return;
        }

        $minWholesaleUnit = $this->resolveMinWholesaleUnit($item);
        if (!$minWholesaleUnit) {
            return;
        }

        $minFactor = (float) ($minWholesaleUnit->conversion_factor > 0 ? $minWholesaleUnit->conversion_factor : 1.0);
        if ($minFactor <= 1.0 + self::EPSILON) {
            return;
        }

        if ($this->isExactMultiple($baseQuantity, $minFactor)) {
            return;
        }

        $minName = $this->resolveUnitName($minWholesaleUnit, $item);
        $breakdown = $this->formatWholesaleBreakdown($item, $baseQuantity, true);
        $factorText = $this->formatNumber($minFactor);

        throw ValidationException::withMessages([
            $errorKey => [
                "لا يمكن تحويل كمية غير مكتملة ({$breakdown}) للصنف [{$item->name}] إلى مخزن الجملة ({$toStore->name})؛ يجب أن تكون الكمية من مضاعفات ({$minName} = {$factorText}).",
            ],
        ]);
    }

    /**
     * منع تفعيل خيار الجملة فقط على مخزن يحتوي فعلياً على كسور من أصغر وحدة جملة مسموحة
     */
    public function assertStoreHasNoFractionalStock(Store $store): void
    {
        $stocks = ItemStock::with(['item.baseUnit', 'item.units.unit'])
            ->where('store_id', $store->id)
            ->whereRaw('ABS(current_quantity) > ?', [self::EPSILON])
            ->get();

        $issues = [];

        foreach ($stocks as $stock) {
            $item = $stock->item;
            if (!$item || $item->item_type === 'service') {
                continue;
            }

            $minWholesaleUnit = $this->resolveMinWholesaleUnit($item);
            if (!$minWholesaleUnit) {
                continue;
            }

            $factor = (float) ($minWholesaleUnit->conversion_factor > 0 ? $minWholesaleUnit->conversion_factor : 1.0);
            if ($factor <= 1.0 + self::EPSILON) {
                continue;
            }

            $baseQty = (float) $stock->current_quantity;
            if (!$this->isExactMultiple($baseQty, $factor)) {
                $issues[] = $item->name . ' (' . $this->formatWholesaleBreakdown($item, $baseQty, true) . ')';
                if (count($issues) >= 5) {
                    break;
                }
            }
        }

        // فحص التشغيلات أيضاً عند تفعيل الباتشات لمنع وجود كسر موزع على باتشين (مثلاً 6 + 6)
        if (empty($issues) && (bool) Setting::get('inventory_enable_batches', false)) {
            $batches = ItemBatch::with(['item.baseUnit', 'item.units.unit'])
                ->where('store_id', $store->id)
                ->whereRaw('ABS(current_quantity) > ?', [self::EPSILON])
                ->get();

            foreach ($batches as $batch) {
                $item = $batch->item;
                if (!$item || !$item->usesBatchTracking()) {
                    continue;
                }

                $minWholesaleUnit = $this->resolveMinWholesaleUnit($item);
                if (!$minWholesaleUnit) {
                    continue;
                }

                $factor = (float) ($minWholesaleUnit->conversion_factor > 0 ? $minWholesaleUnit->conversion_factor : 1.0);
                if ($factor <= 1.0 + self::EPSILON) {
                    continue;
                }

                $baseQty = (float) $batch->current_quantity;
                if (!$this->isExactMultiple($baseQty, $factor)) {
                    $issues[] = $item->name . " [باتش: {$batch->batch_number}] (" . $this->formatWholesaleBreakdown($item, $baseQty, true) . ')';
                    if (count($issues) >= 5) {
                        break;
                    }
                }
            }
        }

        if (!empty($issues)) {
            $list = implode('، ', $issues);

            throw ValidationException::withMessages([
                'wholesale_only' => [
                    "لا يمكن تفعيل وضع الجملة فقط للمخزن ({$store->name}) لوجود كسور قطع قائمة في المخزون: {$list}. يرجى تحويل الكسور أو تسويتها جردياً أولاً.",
                ],
            ]);
        }
    }

    /**
     * تحويل وتنسيق كمية مخزنية بالوحدة المناسبة للمخزن (مع إظهار التفكيك الواضح إن وُجد كسر تاريخي)
     *
     * @return array{
     *     quantity: float,
     *     item_unit_id: int|null,
     *     unit_id: int|null,
     *     unit_name: string,
     *     factor: float,
     *     is_fractional: bool,
     *     label: string
     * }
     */
    public function formatQuantityForStore(?Store $store, Item $item, float $baseQty): array
    {
        $baseUnitName = $item->baseUnit?->name ?? 'وحدة';

        if (!$store || !$store->wholesale_only || $item->item_type === 'service') {
            $baseItemUnit = $this->resolveDisplayUnit($item, null);

            return [
                'quantity'      => round($baseQty, 4),
                'item_unit_id'  => $baseItemUnit?->id,
                'unit_id'       => $item->base_unit_id,
                'unit_name'     => $baseUnitName,
                'factor'        => 1.0,
                'is_fractional' => false,
                'label'         => $this->formatNumber($baseQty) . ' ' . $baseUnitName,
            ];
        }

        $minWholesaleUnit = $this->resolveMinWholesaleUnit($item);
        if (!$minWholesaleUnit) {
            return [
                'quantity'      => round($baseQty, 4),
                'item_unit_id'  => null,
                'unit_id'       => $item->base_unit_id,
                'unit_name'     => $baseUnitName,
                'factor'        => 1.0,
                'is_fractional' => false,
                'label'         => $this->formatNumber($baseQty) . ' ' . $baseUnitName,
            ];
        }

        $factor = (float) ($minWholesaleUnit->conversion_factor > 0 ? $minWholesaleUnit->conversion_factor : 1.0);
        $unitName = $this->resolveUnitName($minWholesaleUnit, $item);

        if (abs($baseQty) <= self::EPSILON) {
            return [
                'quantity'      => 0.0,
                'item_unit_id'  => $minWholesaleUnit->id,
                'unit_id'       => $minWholesaleUnit->unit_id,
                'unit_name'     => $unitName,
                'factor'        => $factor,
                'is_fractional' => false,
                'label'         => '0 ' . $unitName,
            ];
        }

        $isFractional = !$this->isExactMultiple($baseQty, $factor);
        $qtyInMin = round($baseQty / $factor, 4);
        $label = $this->formatWholesaleBreakdown($item, $baseQty, $isFractional, $minWholesaleUnit);

        return [
            'quantity'      => $qtyInMin,
            'item_unit_id'  => $minWholesaleUnit->id,
            'unit_id'       => $minWholesaleUnit->unit_id,
            'unit_name'     => $unitName,
            'factor'        => $factor,
            'is_fractional' => $isFractional,
            'label'         => $label,
        ];
    }

    /**
     * صياغة نص قصير للرصيد في رسائل الخطأ بما يناسب طبيعة المخزن
     */
    public function formatErrorStockLabel(?Store $store, Item $item, float $baseQty): string
    {
        return $this->formatQuantityForStore($store, $item, $baseQty)['label'];
    }

    /**
     * تفكيك الكمية هرمياً على وحدات الجملة المسموحة من الأكبر للأصغر (مع إظهار الوحدة الصغرى عند وجود كسر فعلي فقط)
     */
    protected function formatWholesaleBreakdown(
        Item $item,
        float $baseQty,
        bool $isFractional = false,
        ?ItemUnit $fallbackUnit = null
    ): string {
        $allowedDesc = $this->resolveAllowedWholesaleUnits($item)
            ->sort(function (ItemUnit $a, ItemUnit $b) {
                $factorA = (float) ($a->conversion_factor > 0 ? $a->conversion_factor : 1.0);
                $factorB = (float) ($b->conversion_factor > 0 ? $b->conversion_factor : 1.0);

                if (abs($factorB - $factorA) > self::EPSILON) {
                    return $factorB <=> $factorA;
                }

                return ((int) $b->id) <=> ((int) $a->id);
            })
            ->values();

        $absQty = abs($baseQty);
        $remaining = $absQty;
        $parts = [];
        $seenFactors = [];

        foreach ($allowedDesc as $unit) {
            $factor = (float) ($unit->conversion_factor > 0 ? $unit->conversion_factor : 1.0);
            if ($factor <= 1.0 + self::EPSILON) {
                continue;
            }

            $factorKey = $this->formatNumber($factor);
            if (isset($seenFactors[$factorKey])) {
                continue;
            }
            $seenFactors[$factorKey] = true;

            $whole = (int) floor(($remaining + self::EPSILON) / $factor);
            if ($whole > 0) {
                $parts[] = $this->formatNumber($whole) . ' ' . $this->resolveUnitName($unit, $item);
                $remaining = max(0.0, round($remaining - ($whole * $factor), 4));
            }
        }

        // تجنب عرض الوحدة الصغرى لحالات تعدد وحدات غير متداخلة عندما يكون الرصيد مضاعفاً تاماً لأصغر وحدة جملة
        if ($remaining > self::EPSILON && !$isFractional && $fallbackUnit) {
            $fallbackFactor = (float) ($fallbackUnit->conversion_factor > 0 ? $fallbackUnit->conversion_factor : 1.0);
            if ($fallbackFactor > 1.0 + self::EPSILON && $this->isExactMultiple($baseQty, $fallbackFactor)) {
                $qtyInFallback = round($baseQty / $fallbackFactor, 4);

                return $this->formatNumber($qtyInFallback) . ' ' . $this->resolveUnitName($fallbackUnit, $item);
            }
        }

        if ($remaining > self::EPSILON || empty($parts)) {
            $baseName = $item->baseUnit?->name ?? 'قطعة';
            $parts[] = $this->formatNumber($remaining) . ' ' . $baseName;
        }

        $text = implode(' و ', $parts);

        return $baseQty < 0 ? "-{$text}" : $text;
    }

    /**
     * جلب اسم الوحدة بأمان دون التسبب في استعلامات غير ضرورية عند التحميل المسبق
     */
    protected function resolveUnitName(ItemUnit $itemUnit, Item $item): string
    {
        if ($itemUnit->relationLoaded('unit') && $itemUnit->unit) {
            return $itemUnit->unit->name;
        }

        return $itemUnit->unit?->name ?? $item->baseUnit?->name ?? 'وحدة';
    }

    /**
     * تنسيق الأرقام مع إزالة الأصفار الزائدة بعد الفاصلة العشرية
     */
    protected function formatNumber(float $value): string
    {
        if (abs($value - round($value)) <= self::EPSILON) {
            return number_format(round($value), 0, '.', '');
        }

        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }
}
