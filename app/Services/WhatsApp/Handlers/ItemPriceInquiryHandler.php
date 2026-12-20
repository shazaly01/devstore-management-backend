<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemUnit;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class ItemPriceInquiryHandler implements QueryHandlerInterface
{
    protected WhatsAppCatalogMatcherService $matcher;

    public function __construct(?WhatsAppCatalogMatcherService $matcher = null)
    {
        $this->matcher = $matcher ?? app(WhatsAppCatalogMatcherService::class);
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
            return "⚠️ يرجى تحديد اسم الصنف أو الباركود.\nمثال: *سعر وتوفر [اسم الصنف]*";
        }

        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        $currency = config('app.currency', 'SDG');
        $normalizedSearch = $this->normalizeArabic($search);
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $warningDays = (int) Setting::get('inventory_expiry_warning_days', 90);
        $today = Carbon::today()->toDateString();

        try {
            $query = Item::query()
                ->with([
                    'baseUnit',
                    'units.unit',
                    'units.prices.priceList',
                    'stocks.store',
                ])
                ->where('is_active', true)
                ->where(function ($q) use ($search, $normalizedSearch) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhereRaw(
                            "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                            ["%{$normalizedSearch}%"]
                        )
                        ->orWhereHas('barcodes', function ($bQ) use ($search) {
                            $bQ->where('barcode', 'like', "%{$search}%");
                        });
                })
                ->orderByRaw(
                    'CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END',
                    [$search, "{$search}%"]
                );

            $totalMatches = $query->count();
            $items = $query->take(5)->get();

            // إذا لم يُعثر على تطابق مباشر، نستخدم محرك المطابقة الذكي (الاختصارات مثل BNC/PNC والصوتي والعربي/الإنجليزي)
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
                return "❌ *لم نجد أي صنف فعّال يطابق*: \"{$search}\".\n"
                    . '💡 جرب كتابة جزء من الاسم أو البحث بالباركود مباشرة.';
            }

            $output = "🔍 *استعلام السعر والتوفر*: _{$search}_\n";
            $output .= "-----------------------------------\n";

            foreach ($items as $item) {
                $baseUnitName = $item->baseUnit?->name ?? 'وحدة';
                $output .= "🔹 *{$item->name}*\n";

                // 1. أسعار البيع فقط (ممنوع إظهار سعر التكلفة)
                $priceLines = $this->formatSellingPrices($item, $currency);
                if (!empty($priceLines)) {
                    $output .= "  ├ السعر: " . implode(' | ', $priceLines) . "\n";
                } else {
                    $output .= "  ├ السعر: غير مسعّر حالياً\n";
                }

                // 2. التوفر المخزني والتشغيلات (عند تفعيل نظام الباتشات يُحسب المتاح الصالح للبيع بدقة مع تفاصيل الباتشات)
                if ($batchesEnabled && $item->usesBatchTracking()) {
                    $batchData = $this->resolveSellableBatches($item, $user?->store_id, $blockExpired, $warningDays, $today);
                    $availableBaseQty = $batchData['sellable_qty'];
                    $availabilityIcon = $availableBaseQty > 0 ? '✅' : '⚠️';

                    $output .= "  ├ التوفر (صالح للبيع): {$availabilityIcon} *" . $this->formatQuantity($availableBaseQty) . " {$baseUnitName}*\n";

                    if (!empty($batchData['batches'])) {
                        $output .= "  └ التشغيلات المتاحة (FEFO):\n";
                        foreach ($batchData['batches'] as $batch) {
                            $badge = $batch['status'] === 'expiring_soon'
                                ? " ⏳ ({$batch['days_left']} يوم)"
                                : ' ✅';
                            $output .= "     • `{$batch['batch_number']}`: " . $this->formatQuantity($batch['qty']) . " {$baseUnitName} · 📅 {$batch['expiry_date']}{$badge}\n";
                        }
                        if ($batchData['extra_count'] > 0) {
                            $output .= "     • _(+{$batchData['extra_count']} تشغيلات أخرى — أرسل: باتشات {$item->name})_\n";
                        }
                    } else {
                        $output .= "  └ التشغيلات: _لا توجد تشغيلات صالحة للبيع حالياً_\n";
                    }
                } else {
                    $stocks = $user?->store_id
                        ? $item->stocks->where('store_id', (int) $user->store_id)
                        : $item->stocks;

                    $availableBaseQty = round((float) $stocks->sum('current_quantity'), 2);
                    $availabilityIcon = $availableBaseQty > 0 ? '✅' : '⚠️';
                    $output .= "  ├ التوفر: {$availabilityIcon} *" . $this->formatQuantity($availableBaseQty) . " {$baseUnitName}*\n";

                    // 3. تاريخ صلاحية الصنف عند عدم تفعيل نظام التشغيلات
                    $expiryInfo = $this->resolveNearestExpiry($item, false, $user?->store_id, $today);
                    if ($expiryInfo !== null) {
                        $output .= "  └ أقرب صلاحية: 📅 {$expiryInfo}\n";
                    }
                }
            }

            if ($totalMatches > 5) {
                $more = $totalMatches - 5;
                $output .= "-----------------------------------\n";
                $output .= "💡 توجد *{$more} أصناف أخرى* مطابقة، يرجى كتابة اسم أكثر تحديداً.";
            }

            return trim($output);
        } catch (Throwable $e) {
            Log::error('ItemPriceInquiryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر الاستعلام عن الصنف حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * تنسيق أسعار البيع للوحدات (دون أي إشارة للتكلفة)
     *
     * @return array<int, string>
     */
    protected function formatSellingPrices(Item $item, string $currency): array
    {
        $lines = [];

        foreach ($item->units as $itemUnit) {
            /** @var ItemUnit $itemUnit */
            $unitName = $itemUnit->unit?->name ?? 'وحدة';
            $defaultPrice = (float) ($itemUnit->price ?? 0);

            if ($defaultPrice > 0) {
                $lines[] = '*' . number_format($defaultPrice, 0) . " {$currency}* ({$unitName})";
                continue;
            }

            $firstListPrice = $itemUnit->prices
                ->first(fn ($p) => (float) ($p->price ?? 0) > 0);

            if ($firstListPrice) {
                $listLabel = $firstListPrice->priceList?->name ? " - {$firstListPrice->priceList->name}" : '';
                $lines[] = '*' . number_format((float) $firstListPrice->price, 0) . " {$currency}* ({$unitName}{$listLabel})";
            }
        }

        return $lines;
    }

    /**
     * جلب التشغيلات الصالحة للبيع لصنف معين مرتبة حسب FEFO (بدون أي إشارة للتكلفة)
     *
     * @return array{sellable_qty: float, batches: array<int, array<string, mixed>>, extra_count: int}
     */
    protected function resolveSellableBatches(
        Item $item,
        ?int $storeId,
        bool $blockExpired,
        int $warningDays,
        string $today
    ): array {
        $batchQuery = ItemBatch::query()
            ->where('item_id', $item->id)
            ->where('is_active', true)
            ->where('current_quantity', '>', 0.0001)
            ->fefoOrder();

        if ($storeId) {
            $batchQuery->where('store_id', $storeId);
        }

        if ($blockExpired) {
            $batchQuery->whereDate('expiry_date', '>=', $today);
        }

        $allBatches = $batchQuery->get();
        $sellableQty = round((float) $allBatches->sum('current_quantity'), 2);

        $visible = $allBatches->take(4);
        $extraCount = max(0, $allBatches->count() - $visible->count());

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

    protected function resolveNearestExpiry(Item $item, bool $batchesEnabled, ?int $storeId, string $today): ?string
    {
        if ($batchesEnabled && $item->usesBatchTracking()) {
            $batchQuery = ItemBatch::query()
                ->where('item_id', $item->id)
                ->where('is_active', true)
                ->where('current_quantity', '>', 0.0001)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', $today)
                ->orderBy('expiry_date');

            if ($storeId) {
                $batchQuery->where('store_id', $storeId);
            }

            $nearestBatch = $batchQuery->first();
            if ($nearestBatch && $nearestBatch->expiry_date) {
                return $nearestBatch->expiry_date->format('Y/m/d')
                    . ($nearestBatch->batch_number ? " (تشغيلة {$nearestBatch->batch_number})" : '');
            }

            return null;
        }

        if (!empty($item->expiry_date)) {
            return Carbon::parse($item->expiry_date)->format('Y/m/d');
        }

        return null;
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }

    protected function formatQuantity(float $qty): string
    {
        return fmod($qty, 1.0) == 0.0
            ? (string) (int) $qty
            : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
    }
}
