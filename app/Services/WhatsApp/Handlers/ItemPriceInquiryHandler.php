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

class ItemPriceInquiryHandler implements QueryHandlerInterface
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
        return 'rep_item_inquiry';
    }

    public function getDescription(): string
    {
        return 'استعلام سريع للمندوب والمبيعات عن سعر البيع والتوفر وأقرب تاريخ صلاحية لصنف محدد دون إظهار التكلفة.';
    }

    public function handle(array $parsedIntent): string
    {
        $search = trim((string) ($parsedIntent['item_name'] ?? $parsedIntent['search'] ?? ''));
        if ($search === '') {
            return "⚠️ يرجى تحديد اسم الصنف أو الباركود.\nمثال: " . $this->fmt->code('سعر وتوفر [اسم الصنف]');
        }

        /** @var User|null $user */
        $user     = $parsedIntent['user'] ?? null;
        $storeIds = $user?->store_id ? [(int) $user->store_id] : [];
        $scope    = null;

        if (empty($storeIds)) {
            $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
            $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

            if ($resolved['not_found'] && $resolved['query'] !== null) {
                return $this->costCenters->notFoundMessage($resolved['query']);
            }

            if (!empty($resolved['ids'])) {
                $scope    = $resolved['cost_center']?->name;
                $storeIds = $this->costCenters->resolveStoreIds($resolved['ids']);
                if (empty($storeIds)) {
                    return "ℹ️ لا توجد مخازن مرتبطة بمركز التكلفة ({$scope}) حالياً.";
                }
            }
        }

        $normalizedSearch = $this->normalizeArabic($search);
        $batchesEnabled   = (bool) Setting::get('inventory_enable_batches', false);
        $blockExpired     = (bool) Setting::get('inventory_block_expired_sale', true);
        $warningDays      = (int) Setting::get('inventory_expiry_warning_days', 90);
        $today            = Carbon::today()->toDateString();

        try {
            $query = Item::query()
                ->with([
                    'baseUnit',
                    'units.unit',
                    'units.prices.priceList',
                    'stocks.store',
                ])
                ->where('is_active', true)
                ->where(function ($q) use ($search, $normalizedSearch): void {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhereRaw(
                            "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                            ["%{$normalizedSearch}%"]
                        )
                        ->orWhereHas('barcodes', fn ($bQ) => $bQ->where('barcode', 'like', "%{$search}%"));
                })
                ->orderByRaw(
                    'CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END',
                    [$search, "{$search}%"]
                );

            $totalMatches = $query->count();
            $items        = $query->take(5)->get();

            if ($items->isEmpty()) {
                $items = $this->matcher->searchItems(
                    $search,
                    isset($parsedIntent['alt_name']) ? (string) $parsedIntent['alt_name'] : null,
                    5,
                    ['baseUnit', 'units.unit', 'units.prices.priceList', 'stocks.store']
                );
                $totalMatches = $items->count();
            }

            if ($items->isEmpty()) {
                return $this->fmt->joinSections([
                    '❌ لم نجد صنفاً فعّالاً يطابق: ' . $this->fmt->bold($search),
                    'جرّب جزءاً من الاسم أو البحث بالباركود مباشرة.',
                ]);
            }

            $subtitle  = $scope !== null ? "{$search} · {$scope}" : $search;
            $itemCards = [];

            foreach ($items as $item) {
                $baseUnitName = $item->baseUnit?->name ?? 'وحدة';
                $lines        = ['▫️ ' . $this->fmt->bold((string) $item->name)];

                // 1. أسعار البيع فقط (ممنوع إظهار سعر التكلفة)
                $priceLines = $this->formatSellingPrices($item, $user);
                if (count($priceLines) === 1) {
                    $lines[] = "السعر: {$priceLines[0]}";
                } elseif (count($priceLines) > 1) {
                    $lines[] = 'الأسعار:';
                    foreach ($priceLines as $pl) {
                        $lines[] = "• {$pl}";
                    }
                } else {
                    $lines[] = 'السعر: غير مسعّر حالياً';
                }

                // 2. التوفر المخزني والتشغيلات
                if ($batchesEnabled && $item->usesBatchTracking()) {
                    $batchData        = $this->resolveSellableBatches($item, $storeIds, $blockExpired, $warningDays, $today);
                    $availableBaseQty = $batchData['sellable_qty'];
                    $availabilityIcon = $availableBaseQty > 0 ? '✅' : '⚠️';

                    $lines[] = "المتوفر (صالح للبيع): {$availabilityIcon} " . $this->fmt->bold($this->fmt->qty($availableBaseQty) . " {$baseUnitName}");

                    if (!empty($batchData['batches'])) {
                        $lines[] = $this->fmt->bold('التشغيلات (FEFO):');
                        foreach ($batchData['batches'] as $idx => $batch) {
                            $num   = $idx + 1;
                            $badge = $batch['status'] === 'expiring_soon'
                                ? "باقي {$batch['days_left']} يوم ⏳"
                                : 'صالح ✅';
                            $lines[] = "{$num}. " . $this->fmt->code((string) $batch['batch_number']) . ' — ' . $this->fmt->qty((float) $batch['qty']) . " {$baseUnitName}";
                            $lines[] = "{$batch['expiry_date']} · {$badge}";
                        }
                        if ($batchData['extra_count'] > 0) {
                            $lines[] = $this->fmt->italic("(+{$batchData['extra_count']} تشغيلات أخرى) أرسل: ") . $this->fmt->code("باتشات {$item->name}");
                        }
                    } else {
                        $lines[] = 'لا توجد تشغيلات صالحة للبيع حالياً.';
                    }
                } else {
                    $stocks = !empty($storeIds)
                        ? $item->stocks->whereIn('store_id', $storeIds)
                        : $item->stocks;

                    $availableBaseQty = round((float) $stocks->sum('current_quantity'), 2);
                    $availabilityIcon = $availableBaseQty > 0 ? '✅' : '⚠️';
                    $lines[]          = "المتوفر: {$availabilityIcon} " . $this->fmt->bold($this->fmt->qty($availableBaseQty) . " {$baseUnitName}");

                    if (!empty($item->expiry_date)) {
                        $lines[] = 'أقرب صلاحية: ' . Carbon::parse($item->expiry_date)->format('Y/m/d');
                    }
                }

                $itemCards[] = implode("\n", $lines);
            }

            $footer = $totalMatches > 5
                ? $this->fmt->italic('توجد ' . ($totalMatches - 5) . ' أصناف أخرى مطابقة — اكتب اسماً أكثر تحديداً.')
                : null;

            return $this->fmt->card([
                $this->fmt->header('🔍', 'السعر والتوفر', $subtitle),
                $this->fmt->itemList($itemCards),
                $footer,
            ]);
        } catch (Throwable $e) {
            Log::error('ItemPriceInquiryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر الاستعلام عن الصنف حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * تنسيق أسعار البيع للوحدات (دون أي إشارة للتكلفة).
     *
     * @return array<int, string>
     */
    protected function formatSellingPrices(Item $item, ?User $user = null): array
    {
        $lines = [];

        foreach ($item->units as $itemUnit) {
            /** @var ItemUnit $itemUnit */
            $unitName     = $itemUnit->unit?->name ?? 'وحدة';
            $hasOwnList   = (bool) $user?->scopedPriceListId();
            $defaultPrice = $hasOwnList
                ? app(SellingPriceResolver::class)->resolveForUser($itemUnit, $user)
                : (float) ($itemUnit->price ?? 0);

            if ($defaultPrice > 0) {
                $lines[] = $this->fmt->bold($this->fmt->money($defaultPrice)) . " / {$unitName}";
                continue;
            }

            if ($hasOwnList) {
                continue;
            }

            $firstListPrice = $itemUnit->prices->first(fn ($p): bool => (float) ($p->price ?? 0) > 0);
            if ($firstListPrice) {
                $listLabel = $firstListPrice->priceList?->name ? " · {$firstListPrice->priceList->name}" : '';
                $lines[]   = $this->fmt->bold($this->fmt->money((float) $firstListPrice->price)) . " / {$unitName}{$listLabel}";
            }
        }

        return $lines;
    }

    /**
     * @param  array<int, int>  $storeIds
     * @return array{sellable_qty: float, batches: array<int, array<string, mixed>>, extra_count: int}
     */
    protected function resolveSellableBatches(
        Item $item,
        array $storeIds,
        bool $blockExpired,
        int $warningDays,
        string $today
    ): array {
        $batchQuery = ItemBatch::query()
            ->where('item_id', $item->id)
            ->where('is_active', true)
            ->where('current_quantity', '>', 0.0001)
            ->when(!empty($storeIds), fn ($q) => $q->whereIn('store_id', $storeIds))
            ->fefoOrder();

        if ($blockExpired) {
            $batchQuery->whereDate('expiry_date', '>=', $today);
        }

        $allBatches  = $batchQuery->get();
        $sellableQty = round((float) $allBatches->sum('current_quantity'), 2);
        $visible     = $allBatches->take(4);
        $extraCount  = max(0, $allBatches->count() - $visible->count());

        $formatted = [];
        foreach ($visible as $batch) {
            /** @var ItemBatch $batch */
            $formatted[] = [
                'batch_number' => (string) $batch->batch_number,
                'qty'          => round((float) $batch->current_quantity, 2),
                'expiry_date'  => $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-',
                'days_left'    => $batch->daysUntilExpiry($today),
                'status'       => $batch->getExpiryStatus($warningDays, $today),
            ];
        }

        return [
            'sellable_qty' => $sellableQty,
            'batches'      => $formatted,
            'extra_count'  => $extraCount,
        ];
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
