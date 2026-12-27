<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Setting;
use App\Models\User;
use App\Services\Sales\SellingPriceResolver;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class ItemStockQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppCatalogMatcherService $matcher;
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        ?WhatsAppCatalogMatcherService $matcher = null,
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->matcher     = $matcher ?? app(WhatsAppCatalogMatcherService::class);
        $this->fmt         = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'item_stock';
    }

    public function getDescription(): string
    {
        return 'استعلام عن رصيد الكميات المتوفرة وأسعار البيع لصنف معين أو عدة أصناف.';
    }

    public function handle(array $parsedIntent): string
    {
        $search = trim((string) ($parsedIntent['item_name'] ?? $parsedIntent['search'] ?? ''));
        if ($search === '') {
            return '⚠️ يرجى تحديد اسم الصنف أو الباركود للاستعلام عن المخزون.';
        }

        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $storeIds   = [];
        $scopeLabel = $resolved['cost_center']?->name;

        if (!empty($resolved['ids'])) {
            $storeIds = $this->costCenters->resolveStoreIds($resolved['ids']);
            if (empty($storeIds)) {
                return "ℹ️ لا توجد مخازن مرتبطة بمركز التكلفة ({$scopeLabel}) حالياً.";
            }
        }

        try {
            $results = $this->searchItems($search, $storeIds, $parsedIntent['user'] ?? null);

            if ($results['items']->isEmpty()) {
                return $this->fmt->joinSections([
                    '❌ لم نجد صنفاً يطابق: ' . $this->fmt->bold($search),
                    'جرّب الكلمة الأساسية من الاسم أو البحث بالباركود مباشرة.',
                ]);
            }

            $subtitle  = $scopeLabel !== null ? "{$search} · {$scopeLabel}" : $search;
            $itemCards = [];

            foreach ($results['items'] as $item) {
                $lines = ['▫️ ' . $this->fmt->bold((string) $item['name'])];

                if ($item['price'] !== null && $item['price'] > 0) {
                    $lines[] = 'السعر: ' . $this->fmt->bold($this->fmt->money((float) $item['price'])) . " / {$item['base_unit_name']}";
                }

                $lines[] = 'الرصيد: ' . $this->fmt->bold((string) $item['total_breakdown']);

                if ($item['stores']->count() > 1) {
                    foreach ($item['stores'] as $store) {
                        $lines[] = "• {$store['store_name']}: {$store['breakdown']}";
                    }
                }

                $batchBlock = $this->formatItemBatchesBlock($item);
                if ($batchBlock !== '') {
                    $lines[] = $batchBlock;
                }

                $itemCards[] = implode("\n", $lines);
            }

            $footer = null;
            if (!empty($results['has_more'])) {
                $more = $results['total_count'] - $results['items']->count();
                if ($more > 0) {
                    $footer = $this->fmt->italic("توجد {$more} أصناف أخرى مطابقة — حدد الاسم بدقة أكثر.");
                }
            }

            return $this->fmt->card([
                $this->fmt->header('📦', 'المخزون والأسعار', $subtitle),
                $this->fmt->itemList($itemCards),
                $footer,
            ]);
        } catch (Throwable $e) {
            Log::error('ItemStockQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير المخزون حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     * @return array{total_count: int, has_more: bool, items: \Illuminate\Support\Collection}
     */
    protected function searchItems(string $rawSearch, array $storeIds = [], ?User $user = null): array
    {
        $maxResults       = 5;
        $normalizedSearch = $this->normalizeArabic($rawSearch);
        $batchesEnabled   = (bool) Setting::get('inventory_enable_batches', false);
        $warningDays      = $batchesEnabled ? (int) Setting::get('inventory_expiry_warning_days', 90) : 90;
        $blockExpired     = $batchesEnabled ? (bool) Setting::get('inventory_block_expired_sale', true) : true;
        $today            = Carbon::today()->toDateString();

        $relations = [
            'baseUnit',
            'units.unit',
            'stocks' => function ($q) use ($storeIds): void {
                $q->with('store');
                if (!empty($storeIds)) {
                    $q->whereIn('store_id', $storeIds);
                }
            },
            'prices',
        ];

        if ($batchesEnabled) {
            $relations['batches'] = function ($q) use ($storeIds): void {
                $q->with('store')
                    ->where('current_quantity', '>', 0.0001)
                    ->when(!empty($storeIds), fn ($bq) => $bq->whereIn('store_id', $storeIds))
                    ->orderBy('expiry_date', 'asc')
                    ->orderBy('id', 'asc');
            };
        }

        $query = Item::query()
            ->with($relations)
            ->where(function ($q) use ($rawSearch, $normalizedSearch): void {
                $q->where('name', 'like', "%{$rawSearch}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalizedSearch}%"]
                    )
                    ->orWhereHas('barcodes', fn ($bQ) => $bQ->where('barcode', 'like', "%{$rawSearch}%"));
            })
            ->orderByRaw(
                'CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END',
                [$rawSearch, "{$rawSearch}%"]
            );

        $totalMatches = $query->count();
        $items        = $query->take($maxResults)->get();

        // مطابقة ذكية احتياطية عند عدم وجود تطابق مباشر
        if ($items->isEmpty()) {
            $items = $this->matcher->searchItems($rawSearch, null, $maxResults, [
                'baseUnit',
                'units.unit',
                'stocks' => function ($q) use ($storeIds): void {
                    $q->with('store');
                    if (!empty($storeIds)) {
                        $q->whereIn('store_id', $storeIds);
                    }
                },
                'prices',
            ]);
            if ($batchesEnabled && $items->isNotEmpty()) {
                $items->load([
                    'batches' => function ($q) use ($storeIds): void {
                        $q->with('store')
                            ->where('current_quantity', '>', 0.0001)
                            ->when(!empty($storeIds), fn ($bq) => $bq->whereIn('store_id', $storeIds))
                            ->orderBy('expiry_date', 'asc')
                            ->orderBy('id', 'asc');
                    },
                ]);
            }
            $totalMatches = $items->count();
        }

        $mappedItems = $items->map(function (Item $item) use ($batchesEnabled, $warningDays, $blockExpired, $today, $user): array {
            $baseUnitName = $item->baseUnit->name ?? 'قطعة';

            $storesStock = $item->stocks->map(function ($stock) use ($item): array {
                $baseQty = (float) $stock->current_quantity;

                return [
                    'store_name' => $stock->store->name ?? 'المخزن',
                    'base_qty'   => $baseQty,
                    'breakdown'  => $this->calculateUnitBreakdown($item, $baseQty),
                ];
            });

            $totalBaseQty = (float) $storesStock->sum('base_qty');
            $price        = $this->resolveItemBasePrice($item, $user);

            $usesBatches            = $batchesEnabled && $item->usesBatchTracking();
            $batchLines             = [];
            $extraBatchesCount      = 0;
            $sellableQty            = $totalBaseQty;
            $expiredQty             = 0.0;
            $hasMultipleBatchStores = false;

            if ($usesBatches && $item->relationLoaded('batches') && $item->batches->isNotEmpty()) {
                $allBatches             = $item->batches;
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

                $visibleBatches    = $allBatches->take(5);
                $extraBatchesCount = max(0, $allBatches->count() - $visibleBatches->count());

                foreach ($visibleBatches as $batch) {
                    /** @var ItemBatch $batch */
                    $batchLines[] = [
                        'batch_number' => (string) $batch->batch_number,
                        'expiry_date'  => $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-',
                        'days_left'    => $batch->daysUntilExpiry($today),
                        'status'       => $batch->getExpiryStatus($warningDays, $today),
                        'is_active'    => (bool) $batch->is_active,
                        'store_name'   => $batch->store?->name ?? 'المخزن',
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
     * استخراج سعر بيع الوحدة الأساسية للصنف بدقة.
     */
    protected function resolveItemBasePrice(Item $item, ?User $user = null): ?float
    {
        // المستخدم المرتبط بفئة سعر يرى سعر فئته للوحدة الأساسية فقط
        if ($user?->scopedPriceListId()) {
            $ownUnit = $item->units->first(fn (ItemUnit $u): bool => (int) $u->unit_id === (int) $item->base_unit_id);
            $ownPrice = $ownUnit ? app(SellingPriceResolver::class)->resolveForUser($ownUnit, $user) : 0.0;

            return $ownPrice > 0 ? $ownPrice : null;
        }

        if (!$item->prices || $item->prices->isEmpty()) {
            return null;
        }

        $baseUnitId = $item->base_unit_id;

        $basePriceRecord = $item->prices->first(function ($p) use ($baseUnitId): bool {
            return (isset($p->unit_id) && (int) $p->unit_id === (int) $baseUnitId)
                || (isset($p->item_unit_id) && (int) $p->item_unit_id === (int) $baseUnitId);
        });

        if (!$basePriceRecord && $item->units && $item->units->isNotEmpty()) {
            $baseItemUnit = $item->units->first(function ($u) use ($baseUnitId): bool {
                return (isset($u->unit_id) && (int) $u->unit_id === (int) $baseUnitId)
                    || (isset($u->conversion_factor) && (float) $u->conversion_factor == 1.0);
            });

            if ($baseItemUnit) {
                $basePriceRecord = $item->prices->first(fn ($p): bool => isset($p->item_unit_id) && (int) $p->item_unit_id === (int) $baseItemUnit->id);
            }
        }

        if (!$basePriceRecord) {
            $basePriceRecord = $item->prices->first(fn ($p): bool => (float) ($p->price ?? $p->selling_price ?? 0) > 0);
        }

        if ($basePriceRecord) {
            $val = (float) ($basePriceRecord->price ?? $basePriceRecord->selling_price ?? 0);

            return $val > 0 ? $val : null;
        }

        return null;
    }

    /**
     * تفكيك الكميات بناءً على مصفوفة الوحدات بصيغة نظيفة.
     */
    protected function calculateUnitBreakdown(Item $item, float $baseQty): string
    {
        $baseUnitName = $item->baseUnit->name ?? 'قطعة';

        if (abs($baseQty) < 0.0001) {
            return "0 {$baseUnitName}";
        }

        $units = $item->units
            ->filter(fn ($u): bool => (float) $u->conversion_factor > 1)
            ->sortByDesc(fn ($u): float => (float) $u->conversion_factor);

        if ($units->isEmpty()) {
            return $this->fmt->qty($baseQty) . " {$baseUnitName}";
        }

        $remainingQty = abs($baseQty);
        $parts        = [];

        foreach ($units as $itemUnit) {
            $factor   = (float) $itemUnit->conversion_factor;
            $unitName = $itemUnit->unit->name ?? 'وحدة';

            if ($remainingQty >= $factor) {
                $unitQty      = (int) floor($remainingQty / $factor);
                $remainingQty = fmod($remainingQty, $factor);
                $parts[]      = $this->fmt->qty($unitQty) . " {$unitName}";
            }
        }

        if ($remainingQty > 0.0001 || empty($parts)) {
            $parts[] = $this->fmt->qty($remainingQty) . " {$baseUnitName}";
        }

        $result = implode(' و ', $parts);

        return $baseQty < 0 ? "-{$result}" : $result;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    protected function formatItemBatchesBlock(array $item): string
    {
        if (empty($item['uses_batches']) || empty($item['batches'])) {
            return '';
        }

        $lines       = [];
        $sellableQty = (float) ($item['sellable_qty'] ?? 0);
        $totalQty    = (float) ($item['total_base_qty'] ?? 0);
        $expiredQty  = (float) ($item['expired_qty'] ?? 0);

        if ($expiredQty > 0.0001 || abs($sellableQty - $totalQty) > 0.0001) {
            $lines[] = 'الصالح للبيع: ' . $this->fmt->bold((string) $item['sellable_breakdown']);
            if ($expiredQty > 0.0001) {
                $lines[] = 'منتهي: ' . $item['expired_breakdown'] . ' 🔴';
            }
        }

        $lines[]   = $this->fmt->bold('التشغيلات (FEFO):');
        $showStore = !empty($item['has_multiple_batch_stores']);

        foreach ($item['batches'] as $idx => $batch) {
            $badge = match (true) {
                empty($batch['is_active'])           => 'موقوف ⛔',
                $batch['status'] === 'expired'       => 'منتهي 🔴',
                $batch['status'] === 'expiring_soon' => "باقي {$batch['days_left']} يوم ⏳",
                default                              => 'صالح ✅',
            };

            $num     = $idx + 1;
            $meta    = "{$batch['expiry_date']} · {$badge}";
            if ($showStore) {
                $meta .= " · {$batch['store_name']}";
            }

            $lines[] = "{$num}. " . $this->fmt->code((string) $batch['batch_number']) . " — {$batch['breakdown']}";
            $lines[] = $meta;
        }

        $extra = (int) ($item['extra_batches_count'] ?? 0);
        if ($extra > 0) {
            $lines[] = $this->fmt->italic("(+{$extra} تشغيلات أخرى) أرسل: ") . $this->fmt->code("باتشات {$item['name']}");
        }

        return implode("\n", $lines);
    }

    protected function normalizeArabic(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text);
        $text = preg_replace('/[أإآ]/u', 'ا', (string) $text);
        $text = preg_replace('/ى/u', 'ي', (string) $text);
        $text = preg_replace('/ة/u', 'ه', (string) $text);

        return trim(mb_strtolower((string) $text, 'UTF-8'));
    }
}
