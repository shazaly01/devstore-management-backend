<?php

namespace App\Services\WhatsApp\Handlers;

use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\Traits\HandlesBranchConnections;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Throwable;

class ItemStockQueryHandler implements QueryHandlerInterface
{
    use HandlesBranchConnections;

    protected WhatsAppCatalogMatcherService $matcher;

    public function __construct(?WhatsAppCatalogMatcherService $matcher = null)
    {
        $this->matcher = $matcher ?? app(WhatsAppCatalogMatcherService::class);
    }

    public function getIntentName(): string
    {
        return 'item_stock';
    }

    public function getDescription(): string
    {
        return 'استعلام عن رصيد الكميات المتوفرة وأسعار البيع لصنف معين أو عدة أصناف (مثل: رصيد [اسم الصنف]، سعر وتوفر [اسم الصنف]).';
    }

    public function handle(array $parsedIntent): string
    {
        $search = trim($parsedIntent['item_name'] ?? $parsedIntent['search'] ?? '');
        $targetBranch =$parsedIntent['branch'] ?? 'all';

        if (empty($search)) {
            return "⚠️ يرجى تحديد اسم الصنف أو الباركود للاستعلام عن المخزون.";
        }

        $availableBranchConnections =$this->getAvailableBranchConnections();

        if (empty($availableBranchConnections)) {
            return $this->handleSingleConnection($search,$parsedIntent);
        }

        return $this->handleMultiBranchConnections($search, $targetBranch,$availableBranchConnections);
    }

    /**
     * معالجة الاستعلام لنمط قاعدة البيانات الواحدة
     */
    protected function handleSingleConnection(string $search, array$parsedIntent): string
    {
        $normalizedSearch =$this->normalizeArabic($search);$currency = config('app.currency', 'SDG');

        try {
            $branchResults =$this->searchInBranch(null, $search,$normalizedSearch);

            if (empty($branchResults['items']) or$branchResults['items']->isEmpty()) {
                return "❌ *لم نجد أي صنف يطابق*: \"{$search}\"\n\n"
                     . "💡 *نصائح للوصول لنتيجة دقيقة:*\n"
                     . "• اكتب الكلمة الأساسية فقط من اسم الصنف.\n"
                     . "• يمكنك البحث باستخدام الباركود مباشرة.\n\n"
                     . "📌 *استعلامات أخرى:*\n"
                     . "• `رصيد [اسم الصنف]` · `مبيعات اليوم`";
            }

            $output = "📦 *تقرير توفر المخزون والأسعار*: _{$search}_\n";
            $output .= "-----------------------------------\n";

            foreach ($branchResults['items'] as $item) {
                $output .= "🔹 *{$item['name']}*\n";
                if ($item['price'] !== null and $item['price'] > 0) {
                    $output .= "  ├ السعر: *" . number_format($item['price'], 0) . " {$currency}* ({$item['base_unit_name']})\n";
                }
                $output .= "  ├ إجمالي المخزون: *{$item['total_breakdown']}*\n";

                if ($item['stores']->count() > 1) {
                    foreach ($item['stores'] as $store) {
                        $output .= "  ├─ {$store['store_name']}: {$store['breakdown']}\n";
                    }
                }

                $output .= $this->formatItemBatchesBlock($item);
            }

            if (!empty($branchResults['has_more'])) {$totalMoreItems = $branchResults['total_count'] -$branchResults['items']->count();
                if ($totalMoreItems > 0) {$output .= "-----------------------------------\n";
                    $output .= "💡 *ملاحظة*: توجد *{$totalMoreItems} أصناف أخرى* تطابق كلمة \"{$search}\".\n";
                    $output .= "يرجى تحديد اسم الصنف بدقة أكثر.\n";
                }
            }

            return trim($output);

        } catch (Throwable $e) {
            Log::error("ItemStockQueryHandler SingleConnection Error: " . $e->getMessage());

            return "⚠️ تعذر استخراج تقرير المخزون حالياً، يرجى المحاولة لاحقاً.";
        }
    }

    /**
     * معالجة الاستعلام لنمط الفروع المتعددة
     */
    protected function handleMultiBranchConnections(string $search, string $targetBranch, array$availableBranchConnections): string
    {
        $connectionsToQuery =$this->resolveConnectionsToQuery($targetBranch,$availableBranchConnections);
        $normalizedSearch =$this->normalizeArabic($search);$results = collect();

        foreach ($connectionsToQuery as $branchKey =>$connectionName) {
            try {
                $branchResults = $this->searchInBranch($connectionName, $search,$normalizedSearch);
                if (!empty($branchResults['items']) and $branchResults['items']->isNotEmpty()) {$results->put($branchKey,$branchResults);
                }
            } catch (Throwable $e) {
                Log::error("ItemStockQueryHandler Error [{$branchKey}]: " . $e->getMessage());
            }
        }

        if ($results->isEmpty()) {
            $branchNotice = ($targetBranch !== 'all' and isset($this->branchLabels[$targetBranch]))
                ? " في *{$this->branchLabels[$targetBranch]}*"
                : "";

            return "❌ *لم نجد أي صنف يطابق*: \"{$search}\"{$branchNotice}\n\n"
                 . "💡 *نصائح للوصول لنتيجة دقيقة:*\n"
                 . "• اكتب الكلمة الأساسية فقط من اسم الصنف.\n"
                 . "• تأكد من اختيار الفرع الصحيح.\n"
                 . "• يمكنك البحث باستخدام الباركود مباشرة.\n\n"
                 . "📌 *استعلامات أخرى:*\n"
                 . "• `رصيد [اسم الصنف]` · `مبيعات اليوم`";
        }

        return $this->formatWhatsAppReport($search, $results,$targetBranch);
    }

    /**
     * البحث عن الأصناف ورصيدها مع حل تسعير الوحدة الأساسية
     */
    protected function searchInBranch(?string $connection, string $rawSearch, string $normalizedSearch): array
    {
        $maxResults = 5;
        $batchesEnabled = empty($connection) && (bool) Setting::get('inventory_enable_batches', false);
        $warningDays = $batchesEnabled ? (int) Setting::get('inventory_expiry_warning_days', 90) : 90;
        $blockExpired = $batchesEnabled ? (bool) Setting::get('inventory_block_expired_sale', true) : true;
        $today = Carbon::today()->toDateString();

        $relations = [
            'baseUnit',
            'units.unit',
            'stocks.store',
            'prices',
        ];

        if ($batchesEnabled) {
            $relations['batches'] = function ($q) {
                $q->with('store')
                    ->where('current_quantity', '>', 0.0001)
                    ->orderBy('expiry_date', 'asc')
                    ->orderBy('id', 'asc');
            };
        }

        $query = !empty($connection) ? Item::on($connection) : Item::query();

        $query->with($relations)
        ->where(function ($q) use ($rawSearch, $normalizedSearch) {
            $q->where('name', 'like', "%{$rawSearch}%")
              ->orWhereRaw("
                    LOWER(
                        REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')
                    ) LIKE ?", ["%{$normalizedSearch}%"])
              ->orWhereHas('barcodes', function ($bQ) use ($rawSearch) {
                  $bQ->where('barcode', 'like', "%{$rawSearch}%");
              });
        })
        ->orderByRaw("
            CASE
                WHEN name = ? THEN 1
                WHEN name LIKE ? THEN 2
                ELSE 3
            END
        ", [$rawSearch, "{$rawSearch}%"]);

        $totalMatches = $query->count();
        $items = $query->take($maxResults)->get();

        // عند عدم وجود تطابق مباشر في قاعدة البيانات الواحدة، نستخدم محرك المطابقة الذكي (الاختصارات والصوتي والعربي/الإنجليزي)
        if ($items->isEmpty() && empty($connection)) {
            $items = $this->matcher->searchItems($rawSearch, null, $maxResults, [
                'baseUnit',
                'units.unit',
                'stocks.store',
                'prices',
            ]);
            if ($batchesEnabled && $items->isNotEmpty()) {
                $items->load([
                    'batches' => function ($q) {
                        $q->with('store')
                            ->where('current_quantity', '>', 0.0001)
                            ->orderBy('expiry_date', 'asc')
                            ->orderBy('id', 'asc');
                    },
                ]);
            }
            $totalMatches = $items->count();
        }

        $mappedItems = $items->map(function ($item) use ($batchesEnabled, $warningDays, $blockExpired, $today) {
            $baseUnitName = $item->baseUnit->name ?? 'قطعة';

            $storesStock = $item->stocks->map(function ($stock) use ($item) {
                $baseQty = (float) $stock->current_quantity;
                return [
                    'store_name' => $stock->store->name ?? 'المخزن الرئيسي',
                    'base_qty'   => $baseQty,
                    'breakdown'  => $this->calculateUnitBreakdown($item, $baseQty),
                ];
            });

            $totalBaseQty = (float) $storesStock->sum('base_qty');
            $price = $this->resolveItemBasePrice($item);

            $usesBatches = $batchesEnabled && $item->usesBatchTracking();
            $batchLines = [];
            $extraBatchesCount = 0;
            $sellableQty = $totalBaseQty;
            $expiredQty = 0.0;
            $hasMultipleBatchStores = false;

            if ($usesBatches && $item->relationLoaded('batches') && $item->batches->isNotEmpty()) {
                $allBatches = $item->batches;
                $hasMultipleBatchStores = $allBatches->pluck('store_id')->unique()->count() > 1;

                $expiredQty = round((float) $allBatches
                    ->filter(fn (ItemBatch $b): bool => $b->isExpired($today))
                    ->sum('current_quantity'), 4);

                $sellableQty = round((float) $allBatches
                    ->filter(function (ItemBatch $b) use ($blockExpired, $today): bool {
                        if (!$b->is_active || (float) $b->current_quantity <= 0.0001) {
                            return false;
                        }
                        return !$blockExpired || !$b->isExpired($today);
                    })
                    ->sum('current_quantity'), 4);

                $visibleBatches = $allBatches->take(5);
                $extraBatchesCount = max(0, $allBatches->count() - $visibleBatches->count());

                foreach ($visibleBatches as $batch) {
                    /** @var ItemBatch $batch */
                    $batchLines[] = [
                        'batch_number' => (string) $batch->batch_number,
                        'expiry_date'  => $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-',
                        'days_left'    => $batch->daysUntilExpiry($today),
                        'status'       => $batch->getExpiryStatus($warningDays, $today),
                        'is_active'    => (bool) $batch->is_active,
                        'store_name'   => $batch->store?->name ?? 'المخزن الرئيسي',
                        'breakdown'    => $this->calculateUnitBreakdown($item, (float) $batch->current_quantity),
                    ];
                }
            }

            return [
                'id'                        => $item->id,
                'name'                      => $item->name,
                'price'                     => $price,
                'base_unit_name'            => $baseUnitName,
                'total_base_qty'            => $totalBaseQty,
                'total_breakdown'           => $this->calculateUnitBreakdown($item, $totalBaseQty),
                'stores'                    => $storesStock,
                'uses_batches'              => $usesBatches,
                'sellable_qty'              => $sellableQty,
                'sellable_breakdown'        => $this->calculateUnitBreakdown($item, $sellableQty),
                'expired_qty'               => $expiredQty,
                'expired_breakdown'         => $this->calculateUnitBreakdown($item, $expiredQty),
                'batches'                   => $batchLines,
                'extra_batches_count'       => $extraBatchesCount,
                'has_multiple_batch_stores' => $hasMultipleBatchStores,
            ];
        });

        return [
            'total_count' => $totalMatches,
            'has_more'    => $totalMatches > $maxResults,
            'items'       => $mappedItems,
        ];
    }

    /**
     * استخراج سعر بيع الوحدة الأساسية للصنف بدقة لمنع العشوائية
     */
    protected function resolveItemBasePrice(Item $item): ?float
    {
        if (!$item->prices or$item->prices->isEmpty()) {
            return null;
        }

        $baseUnitId =$item->base_unit_id;

        // 1. البحث عن سعر يطابق الوحدة الأساسية مباشرة
        $basePriceRecord =$item->prices->first(function ($p) use ($baseUnitId) {
            return (isset($p->unit_id) and (int)$p->unit_id === (int)$baseUnitId)
                or (isset($p->item_unit_id) and (int)$p->item_unit_id === (int)$baseUnitId);
        });

        // 2. إذا لم يتطابق، البحث عبر مصفوفة وحدات الصنف عن الوحدة ذات معامل التحويل 1
        if (!$basePriceRecord and $item->units and$item->units->isNotEmpty()) {
            $baseItemUnit =$item->units->first(function ($u) use ($baseUnitId) {
                return (isset($u->unit_id) and (int)$u->unit_id === (int)$baseUnitId)
                    or (isset($u->conversion_factor) and (float)$u->conversion_factor == 1.0);
            });

            if ($baseItemUnit) {
                $basePriceRecord =$item->prices->first(function ($p) use ($baseItemUnit) {
                    return isset($p->item_unit_id) and (int)$p->item_unit_id === (int)$baseItemUnit->id;
                });
            }
        }

        // 3. في حال عدم وجود تخصيص، نأخذ أول سعر بيع موجب مسجل
        if (!$basePriceRecord) {
            $basePriceRecord =$item->prices->first(function ($p) {$val = (float) ($p->price ?? $p->selling_price ?? 0);
                return $val > 0;
            });
        }

        if ($basePriceRecord) {$val = (float) ($basePriceRecord->price ?? $basePriceRecord->selling_price ?? 0);
            return $val > 0 ?$val : null;
        }

        return null;
    }

    /**
     * تفكيك الكميات بناءً على مصفوفة الوحدات
     */
    protected function calculateUnitBreakdown(Item $item, float$baseQty): string
    {
        $baseUnitName =$item->baseUnit->name ?? 'قطعة';

        if ($baseQty == 0) {
            return "0 {$baseUnitName}";
        }

        $units =$item->units
            ->filter(fn($u) => (float)$u->conversion_factor > 1)
            ->sortByDesc(fn($u) => (float)$u->conversion_factor);

        if ($units->isEmpty()) {
            return "{$baseQty} {$baseUnitName}";
        }

        $remainingQty = abs($baseQty);$parts = [];

        foreach ($units as$itemUnit) {
            $factor = (float)$itemUnit->conversion_factor;
            $unitName =$itemUnit->unit->name ?? 'وحدة';

            if ($remainingQty >= $factor) {$unitQty = floor($remainingQty / $factor);
                $remainingQty = fmod($remainingQty, $factor);$parts[] = "{$unitQty} {$unitName}";
            }
        }

        if ($remainingQty > 0 or empty($parts)) {
            $formattedRemaining = (float)$remainingQty;
            $parts[] = "{$formattedRemaining} {$baseUnitName}";
        }

        $result = implode(' و ', $parts);

        return $baseQty < 0 ? "-{$result}" : $result;
    }

    /**
     * تنسيق تقرير المخزون النهائي لرسائل الواتساب
     */
    protected function formatWhatsAppReport(string $search, Collection $results, string$targetBranch): string
    {
        $currency = config('app.currency', 'SDG');
        $output = "📦 *تقرير توفر المخزون والأسعار*: _{$search}_\n";
        $output .= "-----------------------------------\n";

        $totalMoreItems = 0;

        foreach ($results as$branchKey => $branchData) {$label = $this->getBranchLabel($branchKey);
            $output .= "🏢 *الفرع*: {$label}\n";

            foreach ($branchData['items'] as $item) {
                $output .= "🔹 *{$item['name']}*\n";
                if ($item['price'] !== null and $item['price'] > 0) {
                    $output .= "  ├ السعر: *" . number_format($item['price'], 0) . " {$currency}* ({$item['base_unit_name']})\n";
                }
                $output .= "  ├ إجمالي المخزون: *{$item['total_breakdown']}*\n";

                if ($item['stores']->count() > 1) {
                    foreach ($item['stores'] as $store) {
                        $output .= "  ├─ {$store['store_name']}: {$store['breakdown']}\n";
                    }
                }

                $output .= $this->formatItemBatchesBlock($item);
            }

            if (!empty($branchData['has_more'])) {$totalMoreItems += ($branchData['total_count'] -$branchData['items']->count());
            }

            $output .= "\n";
        }

        if ($totalMoreItems > 0) {$output .= "-----------------------------------\n";
            $output .= "💡 *ملاحظة*: توجد *{$totalMoreItems} أصناف أخرى* تطابق كلمة \"{$search}\".\n";
            $output .= "يرجى تحديد اسم الصنف بدقة أكثر.\n";
        }

        return trim($output);
    }

    /**
     * تنسيق تفاصيل تشغيلات (باتشات) الصنف مرتبة حسب FEFO عند تفعيل نظام الباتش في الضبط
     *
     * @param  array<string, mixed>  $item
     */
    protected function formatItemBatchesBlock(array $item): string
    {
        if (empty($item['uses_batches']) || empty($item['batches'])) {
            return '';
        }

        $block = '';
        $sellableQty = (float) ($item['sellable_qty'] ?? 0);
        $totalQty = (float) ($item['total_base_qty'] ?? 0);
        $expiredQty = (float) ($item['expired_qty'] ?? 0);

        if ($expiredQty > 0.0001 || abs($sellableQty - $totalQty) > 0.0001) {
            $block .= "  ├ الصالح للبيع: *{$item['sellable_breakdown']}*";
            if ($expiredQty > 0.0001) {
                $block .= " | 🔴 منتهي: {$item['expired_breakdown']}";
            }
            $block .= "\n";
        }

        $block .= "  └ التشغيلات (FEFO):\n";
        $showStore = !empty($item['has_multiple_batch_stores']);

        foreach ($item['batches'] as $batch) {
            $badge = match (true) {
                empty($batch['is_active'])           => '⛔ موقوف',
                $batch['status'] === 'expired'       => '🔴 منتهي',
                $batch['status'] === 'expiring_soon' => "⏳ ({$batch['days_left']} يوم)",
                default                              => '✅',
            };
            $storeSuffix = $showStore ? " [{$batch['store_name']}]" : '';
            $block .= "     • `{$batch['batch_number']}`: {$batch['breakdown']} · {$batch['expiry_date']} {$badge}{$storeSuffix}\n";
        }

        $extra = (int) ($item['extra_batches_count'] ?? 0);
        if ($extra > 0) {
            $block .= "     • _(+{$extra} تشغيلات أخرى — أرسل: باتشات {$item['name']})_\n";
        }

        return $block;
    }

    /**
     * تطبيع وتجريد النصوص العربية لتسهيل المطابقة
     */
    protected function normalizeArabic(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '',$text);
        $text = preg_replace('/[أإآ]/u', 'ا', $text);
        $text = preg_replace('/ى/u', 'ي', $text);
        $text = preg_replace('/ة/u', 'ه', $text);

        return trim(mb_strtolower($text));
    }
}